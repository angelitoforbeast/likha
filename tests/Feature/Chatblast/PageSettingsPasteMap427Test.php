<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\PageSettingsApi;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 427 (amendment 427-1): Page settings > Paste a row asks the old grid's paste-map (specs 141/152) through the
 * screens' API (/chatbot/pages-api/paste-map, and the bot's identity call to the same PageSettingsApi): the AI's field
 * per cell with the header and the sheet-order guesses, then the Seq order rule. OpenAI is faked; the answer is a mapping.
 * The cells are the staff sheet of PasteSheetColumns427Test (Seq 1a…Seq 10a, Seq Img 1a…Seq Img 10a).
 */
class PageSettingsPasteMap427Test extends ChatblastTestCase
{
    /** @var array<int, string> the user message of every OpenAI call */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.openai.key' => 'test-key', 'services.openai.content_check_model' => 'gpt-4o-mini', 'services.openai.chatbot_paste_map_model' => '',
            'services.openai.ai_checker_prices' => ['gpt-4o-mini' => [0.15, 0.60]]]);
        $this->page('Daily Cart Shop', '123456789');
    }

    /** OpenAI answers $answer (field per cell index; null = none), every time. */
    private function ai(array $byCell): void
    {
        $answer = ['mapping' => array_map(fn ($c, $f) => ['cell' => $c, 'field' => $f ?? 'none', 'confidence' => 'high'], array_keys($byCell), $byCell)];
        Http::fake(['api.openai.com/*' => function (HttpRequest $req) use ($answer) {
            $this->asked[] = $req['messages'][1]['content'][0]['text'];

            return Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]], 'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 200]]);
        }]);
    }

    private function pasteMap(array $cells, ?array $header, array $guesses, string $page = '123456789')
    {
        return $this->postJson('/chatbot/pages-api/paste-map', ['page' => $page, 'cells' => $cells, 'header' => $header, 'guesses' => $guesses]);
    }

    /** "cell:key[:note]" for every cell with a field. */
    private static function flat(array $mapping): array
    {
        return array_values(array_map(fn ($m) => $m['cell'] . ':' . $m['key'] . (isset($m['note']) ? ':' . $m['note'] : ''), array_filter($mapping, fn ($m) => $m['key'] !== null)));
    }

    public function test_S_427_2_the_staff_sheet_header_and_row_go_to_the_ai_with_the_name_guesses_and_come_back_in_their_fields(): void
    {
        $this->actingAs($this->user());
        [$names, $values] = PasteSheetColumns427Test::staffCells();
        // The guesses as the editor makes them (positionKeys by the header's names): page columns are no field.
        $guesses = [null, null, 'price'];
        for ($n = 1; $n <= 10; $n++) $guesses[] = 'seq_' . $n;
        for ($n = 1; $n <= 10; $n++) $guesses[] = 'seq_img_' . $n;
        $guesses[] = null;
        $this->ai($guesses);

        $res = $this->pasteMap($values, $names, $guesses)->assertOk()->json();

        $want = ['2:price'];
        for ($n = 1; $n <= 10; $n++) $want[] = (2 + $n) . ':seq_' . $n;
        for ($n = 1; $n <= 10; $n++) $want[] = (12 + $n) . ':seq_img_' . $n;
        // The old rule (spec 152) also sweeps the staff's own text column after the last Seq into the next Seq: as before.
        $want[] = '23:seq_11:in order after Seq 10';
        $this->assertSame($want, self::flat($res['mapping']));
        $this->assertCount(1, $this->asked);
        foreach (['[3] Seq 1a', '[13] Seq Img 1a', '[3] Hi po! Follow-up 1 / line 2 with "quote" ✅', '[13] https://botcake.pro/i/new1.jpg', "Position guesses (by cell index):\n[2] price\n[3] seq_1"] as $part) {
            $this->assertStringContainsString($part, $this->asked[0]);
        }
        $this->assertStringNotContainsString('Daily Cart', json_encode($res), 'a mapping only, never a value');
    }

    public function test_S_427_3_a_row_without_header_follows_the_old_seq_order_rule_after_the_ai(): void
    {
        $this->actingAs($this->user());
        [, $values] = PasteSheetColumns427Test::staffCells();
        // The AI places the price, the first text and the first image only; the old rule continues Seq 2… and Seq Img 2… in sheet order.
        $this->ai([2 => 'price', 3 => 'seq_1', 13 => 'seq_img_1']);

        $res = $this->pasteMap($values, null, [null, null, null, null, 'price', 'quantity'])->assertOk()->json();

        $want = ['2:price', '3:seq_1'];
        for ($n = 2; $n <= 10; $n++) $want[] = (2 + $n) . ':seq_' . $n . ':in order after Seq ' . ($n - 1);
        $want[] = '13:seq_img_1';
        for ($n = 2; $n <= 10; $n++) $want[] = (12 + $n) . ':seq_img_' . $n . ':in order after Seq Img ' . ($n - 1);
        $want[] = '23:seq_11:in order after Seq 10';
        $this->assertSame($want, self::flat($res['mapping']));
        $this->assertStringContainsString('No header line.', $this->asked[0]);
    }

    public function test_S_427_3_without_the_ai_the_screen_is_told_to_use_the_header_or_position_mapping(): void
    {
        $this->actingAs($this->user());
        config(['services.openai.key' => '']);
        Http::fake();

        $this->pasteMap(['299', 'Hi'], null, ['price', 'quantity'])->assertOk()
            ->assertExactJson(['fallback' => true, 'note' => 'AI mapping is off (no OpenAI key), so the header/position mapping was used.']);
        Http::assertNothingSent();
    }

    public function test_S_427_the_paste_map_action_keeps_the_screens_rights_pages_and_limit(): void
    {
        $this->assertSame('POST', PageSettingsApi::ACTIONS['paste-map']);
        $this->actingAs($this->user());
        $this->ai([0 => 'price']);

        $this->getJson('/chatbot/pages-api/paste-map')->assertStatus(405);
        $this->pasteMap(['299'], null, [], 'Not A Page')->assertStatus(422);
        for ($i = 1; $i < PageSettingsApi::PASTE_MAP_MAX; $i++) $this->pasteMap(['299'], null, ['price'])->assertOk();
        $this->pasteMap(['299'], null, ['price'])->assertStatus(429)->assertJsonPath('error', 'Too many pastes. Try again in a minute.');
    }

    /** Review 427: one person has 30 AI pastes a minute across the old grid's route and Page settings, not 30 on each. */
    public function test_S_427_the_old_grid_and_page_settings_share_one_limit(): void
    {
        $this->actingAs($this->user());
        $this->ai([0 => 'price']);

        for ($i = 0; $i < 20; $i++) $this->postJson('/chatbot/paste-map', ['page_name' => 'Daily Cart Shop', 'cells' => ['299']])->assertOk();
        for ($i = 20; $i < PageSettingsApi::PASTE_MAP_MAX; $i++) $this->pasteMap(['299'], null, ['price'])->assertOk();
        $this->pasteMap(['299'], null, ['price'])->assertStatus(429);
        $this->postJson('/chatbot/paste-map', ['page_name' => 'Daily Cart Shop', 'cells' => ['299']])->assertStatus(429);
    }
}
