<?php

namespace Tests\Feature\Company\S368d\M;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\Task;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d merge, the reviewer's rulings on slice A's open points (both companies active; likha is the server's
 * company, so its CEO is the owner, D12):
 * - ruling 2: the owner's first Page Settings save on a page with no company tags it with the owner's company;
 * - ruling 3: /owner/nav-settings is the owner's only (404 for another CEO); /owner/access-report shows another CEO only
 *   their company's counts; the staff lists of the task, everyday-task and chat screens show the viewer's company's staff
 *   (the owner sees all), and a pick of another company's person is refused.
 */
class OwnerScreensCompanyTest extends JntCompanyTestCase
{
    private User $owner;
    private User $ceoI;
    private User $staffL;
    private User $staffI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->staffL = $this->signIn('likha', 'Data Encoder');
        $this->staffI = $this->signIn('incepxion', 'Data Encoder');
        $this->ceoI = $this->signIn('incepxion');
        $this->owner = $this->signIn('likha');
        foreach ([$this->staffL, $this->staffI, $this->ceoI, $this->owner] as $u) {
            $u->employeeProfile()->update(['name' => $u->name]);
        }
    }

    // ---- ruling 2 ----

    public function test_368d_m_r2_the_owner_s_first_save_on_a_page_with_no_company_tags_it_with_the_owner_s_company(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Shop New', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5501'])->assertOk();
        Company::flush();
        $this->assertSame('likha', Company::tagOf('Shop New'));

        $this->post('/chatblast/page-settings', ['page_name' => 'Shop Store', 'provider' => 'botcake', 'key' => 'flow.shipping', 'value' => '5502'])->assertRedirect();
        Company::flush();
        $this->assertSame('likha', Company::tagOf('Shop Store'));
    }

    // ---- ruling 3: /owner/nav-settings ----

    public function test_368d_m_r3_nav_settings_is_the_owner_s_only(): void
    {
        $this->actingAs($this->ceoI);
        $this->get('/owner/nav-settings')->assertNotFound();
        $this->post('/owner/nav-settings', ['visibility' => []])->assertNotFound();
        $this->post('/owner/nav-settings/reset')->assertNotFound();
        $this->post('/owner/nav-settings/add-route', ['url' => '/x', 'label' => 'X'])->assertNotFound();

        $this->actingAs($this->owner);
        $this->get('/owner/nav-settings')->assertOk();
    }

    // ---- ruling 3: /owner/access-report ----

    public function test_368d_m_r3_access_report_counts_only_the_ceo_s_company_and_the_owner_sees_all(): void
    {
        $day = now()->setTimezone('Asia/Manila')->toDateString();
        foreach ([[$this->staffL, '/likha/page'], [$this->staffI, '/incepxion/page']] as [$u, $path]) {
            DB::table('access_records')->insert(['user_id' => $u->id, 'role' => 'Data Encoder', 'path_pattern' => $path,
                'decision' => 'would_block', 'day' => $day, 'hits' => 3, 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($this->ceoI);
        $rows = $this->get('/owner/access-report')->assertOk()->viewData('rows');
        $this->assertSame(['/incepxion/page'], collect($rows)->pluck('path_pattern')->all());

        $this->actingAs($this->owner);
        $rows = $this->get('/owner/access-report')->assertOk()->viewData('rows');
        $this->assertEqualsCanonicalizing(['/likha/page', '/incepxion/page'], collect($rows)->pluck('path_pattern')->all());
    }

    // ---- ruling 3: task and everyday-task staff lists ----

    private function pickable(string $url): array
    {
        $byRole = $this->get($url)->assertOk()->viewData('usersByRole');

        return collect($byRole)->flatten(1)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    private function ids(User ...$users): array
    {
        return collect($users)->map(fn ($u) => (int) $u->id)->sort()->values()->all();
    }

    /** Spec 381 L23: the task pickers are not owner screens; the owner (default company's CEO) lists its company's staff. */
    public function test_368d_m_r3_task_pickers_list_the_viewer_s_company_staff_the_owner_too(): void
    {
        foreach (['/task/create', '/task/create-everyday-task'] as $url) {
            $this->actingAs($this->ceoI);
            $this->assertSame($this->ids($this->staffI, $this->ceoI), $this->pickable($url), $url);
            $this->actingAs($this->owner);
            $this->assertSame($this->ids($this->staffL, $this->owner), $this->pickable($url), $url);
        }
    }

    /** Spec 381 L39: a pick of another company's person is refused; nothing is created. */
    public function test_368d_m_r3_a_task_for_another_company_s_person_is_not_created(): void
    {
        $this->actingAs($this->ceoI);
        $this->post('/task/create', ['name' => 'Count stock', 'type' => 'daily', 'priority_score' => 50, 'due_date' => '2026-12-13',
            'target_users' => [$this->staffI->id, $this->staffL->id]])->assertSessionHasErrors('target_users');
        $this->assertSame(0, Task::count());

        $this->post('/task/create-everyday-task', ['name' => 'Count stock', 'type' => 'daily', 'priority_score' => 50,
            'target_users' => [$this->staffI->id, $this->staffL->id]])->assertSessionHasErrors('target_users');
        $this->assertSame(0, DB::table('everyday_tasks')->count());
    }

    // ---- ruling 3: chat people (direct chats and group pickers) ----

    public function test_368d_m_r3_chat_people_and_picks_keep_to_the_viewer_s_company_the_owner_too(): void
    {
        $this->actingAs($this->ceoI);
        $people = collect($this->getJson('/chat/people')->assertOk()->json('people'))->pluck('id')->sort()->values()->all();
        $this->assertSame($this->ids($this->staffI), $people);
        $this->postJson('/chat/direct', ['user_id' => $this->staffL->id])->assertStatus(422);
        $this->postJson('/chat/groups', ['title' => 'Team', 'user_ids' => [$this->staffI->id, $this->staffL->id]])->assertStatus(422);
        $this->postJson('/chat/groups', ['title' => 'Team', 'user_ids' => [$this->staffI->id]])->assertOk();

        // Spec 381 L23 and L39: the people list and the direct-chat pick by id are the owner's company's too.
        $this->actingAs($this->owner);
        $people = collect($this->getJson('/chat/people')->assertOk()->json('people'))->pluck('id')->sort()->values()->all();
        $this->assertSame($this->ids($this->staffL), $people);
        $this->postJson('/chat/direct', ['user_id' => $this->staffI->id])->assertStatus(422);
    }
}
