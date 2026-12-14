<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 Guard-1 group 14: /chatblast/chats and /chatbot/chats list only the viewer's pages (the page picker and the
 * Setup box), whatever page ids the chats table holds.
 */
class G14ChatsPageListTest extends AChatbotCase
{
    public function test_S_381_1_G14_chats_page_lists_are_the_viewers(): void
    {
        $this->chatbotPages();
        $this->setting('Shop L', 'botcake', 'chat.key', 'key-l');
        $this->setting('Shop I', 'botcake', 'chat.key', 'key-i');
        $this->chat('1001', 'Shop L', '501', 'Lara Likha');
        $this->chat('2001', 'Shop I', '601', 'Ines Incepxion');

        foreach (['likha' => ['1001', 'Shop L', 'Lara Likha', 'Ines Incepxion'], 'incepxion' => ['2001', 'Shop I', 'Ines Incepxion', 'Lara Likha']] as $co => [$id, $name, $own, $other]) {
            $this->signIn($co);
            foreach (['/chatblast/chats', '/chatbot/chats'] as $url) {
                $r = $this->get($url)->assertOk();
                $this->assertSame([$id], collect($r->viewData('pages'))->pluck('page_id')->map(fn ($v) => (string) $v)->all(), "{$co} {$url}");
                $this->assertSame([$name], array_column($r->viewData('setup')['pages'], 'name'), "{$co} {$url}");
                $this->assertSame([true], array_column($r->viewData('setup')['pages'], 'has_key'));
                $r->assertSee($own)->assertDontSee($other);
            }
        }
    }
}
