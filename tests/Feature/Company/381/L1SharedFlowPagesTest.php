<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L1 (S-381.2): a shared flow used by a page of each company. The sheet customers, the sheet preview, the graph
 * and the editor show only the viewer's pages; a flow the other company uses can't be deleted, and the error doesn't name
 * their pages.
 */
class L1SharedFlowPagesTest extends AChatbotCase
{
    private function sharedFlow(): \App\Models\ChatbotFlow
    {
        $this->chatbotPages();
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->useFlow('Shop I', $flow);
        $this->chat('1001', 'Shop L', '501', 'Lara Likha');
        $this->chat('2001', 'Shop I', '601', 'Ines Incepxion');

        return $flow;
    }

    public function test_S_381_1_L1_sheet_customers_graph_and_editor_list_only_own_pages(): void
    {
        $flow = $this->sharedFlow();

        $this->signIn('likha');
        $labels = array_column($this->getJson("/chatbot/flows/{$flow->id}/sheet-customers")->assertOk()->json('customers'), 'label');
        $this->assertCount(1, $labels);
        $this->assertStringContainsString('Lara Likha', $labels[0]);
        $this->assertSame(['Shop L'], $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('pages'));

        $this->signIn('incepxion');
        $labels = array_column($this->getJson("/chatbot/flows/{$flow->id}/sheet-customers")->assertOk()->json('customers'), 'label');
        $this->assertCount(1, $labels);
        $this->assertStringContainsString('Ines Incepxion', $labels[0]);
        $this->assertSame(['Shop I'], $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('pages'));
    }

    public function test_S_381_2_L1_preview_of_the_other_company_chat_is_404_and_delete_names_no_foreign_page(): void
    {
        $flow = $this->sharedFlow();
        $foreign = (int) \Illuminate\Support\Facades\DB::table('botcake_chats')->where('page_id', '2001')->value('id');
        $own = (int) \Illuminate\Support\Facades\DB::table('botcake_chats')->where('page_id', '1001')->value('id');

        $this->signIn('likha');
        $this->postJson("/chatbot/flows/{$flow->id}/sheet-preview", ['chat_id' => $foreign, 'columns' => ['{{name}}']])->assertNotFound();
        $this->assertNotSame(404, $this->postJson("/chatbot/flows/{$flow->id}/sheet-preview", ['chat_id' => $own, 'columns' => ['{{name}}']])->status());

        // Used by both: can't be deleted; the error names the own page only.
        $error = (string) $this->deleteJson("/chatbot/flows/{$flow->id}")->assertStatus(422)->json('error');
        $this->assertStringContainsString('Shop L', $error);
        $this->assertStringNotContainsString('Shop I', $error);

        // Used by the other company only: still can't be deleted, and no page is named.
        $this->signIn('incepxion');
        \App\Models\PageSetting::where('page_name', 'Shop I')->where('key', 'flow_id')->update(['active' => false]);
        $this->signIn('likha');
        // Now only Shop L uses it; for incepxion it is used by another company only.
        $this->signIn('incepxion');
        $error = (string) $this->deleteJson("/chatbot/flows/{$flow->id}")->assertStatus(422)->json('error');
        $this->assertStringNotContainsString('Shop L', $error);
        $this->assertStringContainsString('another company', $error);
        $this->assertDatabaseHas('chatbot_flows', ['id' => $flow->id]);
    }

    public function test_S_381_3_L1_one_company_lists_its_pages_as_before(): void
    {
        $this->chatbotPages(false);
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('pages'));
        $this->assertStringContainsString('Shop L', (string) $this->deleteJson("/chatbot/flows/{$flow->id}")->assertStatus(422)->json('error'));
    }

    public function test_S_381_1_L1_rename_keeps_every_company_page_on_the_shared_flow_name(): void
    {
        $flow = $this->sharedFlow();
        $this->signIn('likha');
        $this->postJson("/chatbot/flows/{$flow->id}/rename", ['name' => 'Renamed'])->assertOk();
        foreach (['Shop L', 'Shop I'] as $page) {
            $this->assertSame('Renamed', \App\Models\PageSetting::where('page_name', $page)->where('provider', 'chatbot')->where('key', 'flow')->where('active', true)->value('value'));
        }
    }
}
