<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatbot\ChatbotResults;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L6: /chatbot/results Compare, kind botfield: a and b are page_settings ids from the query. Another company's
 * id is unknown (no label, key, date or value); the viewer's own id shows as before.
 */
class L6ResultsBotfieldTest extends AChatbotCase
{
    private function sides(string $co, int $a, int $b): array
    {
        $f = ChatbotResults::filters(['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]);
        $out = Company::as($co, fn () => app(ChatbotResults::class)->compare($f, 'botfield', $a, $b));

        return [$out['a']['label'], $out['b']['label']];
    }

    public function test_S_381_1_L6_other_company_botfield_id_is_unknown(): void
    {
        $this->chatbotPages();
        $own = $this->setting('Shop L', 'chatbot', 'promo_l', 'Likha secret promo');
        $foreign = $this->setting('Shop I', 'chatbot', 'promo_i', 'Incepxion secret promo');

        [$a, $b] = $this->sides('likha', $own->id, $foreign->id);
        $this->assertSame('promo_l', $a['botfield']);
        $this->assertSame('Likha secret promo', $a['value']);
        $this->assertNull($b['botfield']);
        $this->assertArrayNotHasKey('value', $b);
        $this->assertStringNotContainsString('Incepxion', json_encode($b));
    }

    public function test_S_381_3_L6_one_company_unchanged(): void
    {
        $this->chatbotPages(false);
        $one = $this->setting('Shop L', 'chatbot', 'promo_l', 'A');
        $two = $this->setting('Shop L', 'chatbot', 'promo_m', 'B');
        [$a, $b] = $this->sides('likha', $one->id, $two->id);
        $this->assertSame(['promo_l', 'A', 'promo_m', 'B'], [$a['botfield'], $a['value'], $b['botfield'], $b['value']]);
    }
}
