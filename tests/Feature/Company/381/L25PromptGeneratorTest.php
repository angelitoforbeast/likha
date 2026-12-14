<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L25: the prompt generator's history (prompt_generations) and the saved versions of a prompt
 * (prompt_generator_prompt_versions) are the viewer's company's, by the user who made them. The prompt settings
 * themselves (prompt_generator_settings) have no company key: a follow-up.
 */
class L25PromptGeneratorTest extends SweepPeopleTestCase
{
    private function seedPrompts(): array
    {
        $this->twoCompaniesWithStaff();
        $ids = [];
        foreach ([[$this->lina, 'Lina store'], [$this->ivo, 'Ivo store']] as [$u, $store]) {
            $ids[$store] = DB::table('prompt_generations')->insertGetId(['mode' => 'template', 'store_name' => $store, 'output' => 'out ' . $store,
                'user_id' => $u->id, 'user_name' => $u->name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('prompt_generator_prompt_versions')->insert(['prompt_key' => 'sales_template', 'content' => 'Version by ' . $store,
                'user_id' => $u->id, 'created_at' => now()]);
        }

        return $ids;
    }

    public function test_S_381_1_L25_prompt_history_and_versions_are_the_viewers_company(): void
    {
        $ids = $this->seedPrompts();
        $bad = [];
        foreach (['likha' => ['Lina store', 'Ivo store'], 'incepxion' => ['Ivo store', 'Lina store']] as $co => [$own, $other]) {
            $this->signIn($co);
            $html = $this->get('/prompt-generator/history')->assertOk()->getContent();
            if (!str_contains($html, $own) || str_contains($html, $other)) $bad[] = "{$co} history";
            if ($this->get('/prompt-generator/history/' . $ids[$other])->status() !== 404) $bad[] = "{$co} history/{id} of the other company";
            $this->get('/prompt-generator/history/' . $ids[$own])->assertOk();
            $html = $this->get('/prompt-generator/settings/prompts')->assertOk()->getContent();
            if (!str_contains($html, 'Version by ' . $own) || str_contains($html, 'Version by ' . $other)) $bad[] = "{$co} prompt versions";
        }
        $this->assertSame([], $bad);
    }
}
