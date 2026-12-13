<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Models\PlaybookProblem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368e E2.3 (review proof PlaybookRolesCrossCompanyTest, playbook part): /playbook had no company check. A problem
 * now belongs to the company of the one who wrote it: everyone, the owner too (spec 368l), sees only their own, and
 * another company's problem is 404 and unchanged.
 */
class PlaybookCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function problem(User $by, string $title): PlaybookProblem
    {
        return PlaybookProblem::create(['title' => $title, 'category' => 'Other', 'severity' => 'high', 'status' => 'open',
            'description' => 'd', 'solution' => 's', 'created_by' => $by->id]);
    }

    public function test_second_company_neither_reads_changes_nor_deletes_server_company_playbook(): void
    {
        $l = $this->signIn('likha');
        $p = $this->problem($l, 'Likha internal problem');
        DB::table('playbook_checklist_items')->insert(['playbook_problem_id' => $p->id, 'label' => 'Step', 'is_done' => false,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->signIn('incepxion');
        $this->get('/playbook')->assertOk()->assertDontSee('Likha internal problem');
        $this->get('/playbook/' . $p->id)->assertNotFound();
        $this->get('/playbook/' . $p->id . '/edit')->assertNotFound();
        $this->put('/playbook/' . $p->id, ['title' => 'Renamed by incepxion', 'severity' => 'low', 'status' => 'open'])->assertNotFound();
        $this->post('/playbook/' . $p->id . '/checklist', ['done_ids' => []])->assertNotFound();
        $this->post('/playbook/' . $p->id . '/recurrence', ['occurred_at' => now()->toDateString()])->assertNotFound();
        $this->delete('/playbook/' . $p->id)->assertNotFound();

        $row = PlaybookProblem::find($p->id);
        $this->assertNotNull($row);
        $this->assertSame('Likha internal problem', $row->title);
        $this->assertSame(1, (int) $row->times_seen);
        $this->assertSame(0, DB::table('playbook_recurrences')->count());
    }

    public function test_second_company_keeps_its_own_playbook(): void
    {
        $i = $this->signIn('incepxion');
        $p = $this->problem($i, 'Incepxion problem');

        $this->get('/playbook')->assertOk()->assertSee('Incepxion problem');
        $this->get('/playbook/' . $p->id)->assertOk()->assertSee('Incepxion problem');
        $this->delete('/playbook/' . $p->id)->assertRedirect();
        $this->assertNull(PlaybookProblem::find($p->id));
    }

    /** Spec 368l (iii), "sariling company lang": the owner sees only his own company's problems. */
    public function test_owner_sees_only_his_own_company_problems(): void
    {
        $i = $this->person('incepxion', 'CEO');
        $p = $this->problem($i, 'Incepxion problem for the owner');
        $own = $this->problem($this->person('likha', 'Marketing'), 'Likha problem for the owner');

        $this->signIn('likha');
        $this->get('/playbook')->assertOk()->assertDontSee('Incepxion problem for the owner')->assertSee('Likha problem for the owner');
        $this->get('/playbook/' . $p->id)->assertNotFound();
        $this->get('/playbook/' . $own->id)->assertOk();
    }
}
