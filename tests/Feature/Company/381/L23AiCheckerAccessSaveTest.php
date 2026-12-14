<?php

namespace Tests\Feature\Company\S381;

use App\Support\AiCheckerAccess;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L23 (review): `ai_checker_allowed_user_ids` is one key holding both companies' ids (the data move merged them).
 * The access page lists only the viewer's company's people, so a save replaces only that company's ids: the other
 * company's ids stay. A posted id of another company that is not already allowed is refused.
 */
class L23AiCheckerAccessSaveTest extends SweepPeopleTestCase
{
    public function test_S_381_1_L23_a_save_keeps_the_other_company_s_allowed_ids(): void
    {
        $this->twoCompaniesWithStaff();
        $lina2 = $this->staff('Staff Lina Two', 'likha', 'Role Lina');
        AiCheckerAccess::setAllowedUserIds([$this->lina->id, $this->ivo->id]);

        $this->signIn('likha');
        $this->post('/encoder/checker_1/ai-checker/access', ['user_ids' => [$lina2->id]])->assertRedirect();

        $ids = AiCheckerAccess::allowedUserIds();
        sort($ids);
        $expected = [(int) $lina2->id, (int) $this->ivo->id];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function test_S_381_1_L23_a_new_id_of_another_company_is_refused(): void
    {
        $this->twoCompaniesWithStaff();
        AiCheckerAccess::setAllowedUserIds([$this->lina->id]);

        $this->signIn('likha');
        $this->postJson('/encoder/checker_1/ai-checker/access', ['user_ids' => [$this->lina->id, $this->ivo->id]])->assertStatus(422);
        $this->assertSame([(int) $this->lina->id], AiCheckerAccess::allowedUserIds());
    }

    public function test_S_381_3_L23_one_company_saves_the_list_as_posted(): void
    {
        $this->pageOf('Shop L', 'likha');
        $a = $this->staff('Staff Uno', 'likha', 'Role Uno');
        $b = $this->staff('Staff Dos', 'likha', 'Role Uno');
        AiCheckerAccess::setAllowedUserIds([$a->id]);

        $this->signIn('likha');
        $this->post('/encoder/checker_1/ai-checker/access', ['user_ids' => [$b->id]])->assertRedirect();
        $this->assertSame([(int) $b->id], AiCheckerAccess::allowedUserIds());
    }
}
