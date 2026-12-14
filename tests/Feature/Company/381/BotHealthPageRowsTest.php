<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatbot\BotHealth;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 follow-up: BotHealth::botOfPages and flowSpans read the page settings of the viewer's company only (by page,
 * and on a shared channel the viewer's own rows): another company's bot and flow history don't feed this company's health.
 */
class BotHealthPageRowsTest extends AChatbotCase
{
    public function test_S_381_1_bothealth_bot_and_flow_spans_are_the_viewers(): void
    {
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw-key']);
        $this->chatbotPages();
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->useFlow('Shop I', $flow);
        $this->setting('Shop I', 'chatbot', 'provider', 'gateway');

        $l = Company::as('likha', fn () => [BotHealth::botOfPages(), BotHealth::flowSpans()]);
        $i = Company::as('incepxion', fn () => [BotHealth::botOfPages(), BotHealth::flowSpans()]);

        $this->assertSame(['1001'], array_map('strval', array_keys($l[1])));
        $this->assertSame(['2001'], array_map('strval', array_keys($i[1])));
        $this->assertSame('Botcake', $l[0]['1001']);
        $this->assertNotSame('Botcake', $i[0]['2001']);
        $this->assertSame('Botcake', $l[0]['2001']); // not read for likha: the default, no other company's setting
    }
}
