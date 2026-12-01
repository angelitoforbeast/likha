<?php

use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 348: the throwaway SQLite file and made-up pages for browser348.mjs, which runs it (it isn't in a test suite). It stops
 * unless the database is its own new file. PAGES348, SCALE348 and REUSE348 set the number of pages, the length of the chatbot
 * texts, and how much of them is repeated (how well they compress).
 */
class Seed348Test extends ChatblastTestCase
{
    private array $words = [];
    private array $pool = [];

    protected function setUp(): void
    {
        $file = str_replace('\\', '/', (string) getenv('WORK348')) . '/db.sqlite';
        if (getenv('DB_CONNECTION') !== 'sqlite' || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $file || !is_file($file) || filesize($file) !== 0) {
            throw new RuntimeException('Refusing to run: only for its own new and empty SQLite file.');
        }
        parent::setUp();
        if (str_replace('\\', '/', (string) DB::connection()->getDatabaseName()) !== $file) throw new RuntimeException('Refusing to run: another database is open.');
    }

    private function text(int $len): string
    {
        for ($t = ''; mb_strlen($t) < $len;) {
            if ($this->pool && $len > 60 && mt_rand(0, 999) < (float) getenv('REUSE348') * 1000) { $t .= $this->pool[mt_rand(0, count($this->pool) - 1)] . ' '; continue; }
            $t .= $this->words[mt_rand(0, 699)] . match (mt_rand(0, 40)) { 0 => "\n", 1 => ' 😊 ', 2 => ' ₱' . mt_rand(100, 999) . ' ', 3 => ' "po" ', 4 => '<br>', 5 => " Ma'am/Sir ", default => ' ' };
        }

        return trim($t);
    }

    private function list(int $n): string
    {
        $items = array_map(fn ($k) => ['id' => (string) mt_rand(1000000, 9999999), 'name' => ucwords($this->words[mt_rand(0, 699)]) . ' ' . $k], range(1, $n));

        return json_encode(App\Services\ChatblastSetupCheck::options($items, 'Shipping status'), JSON_UNESCAPED_UNICODE);
    }

    public function test_seed(): void
    {
        mt_srand(348);
        for ($i = 0; $i < 700; $i++) {
            for ($w = '', $k = mt_rand(1, 4); $k > 0; $k--) $w .= 'bkdghlmnprstwy'[mt_rand(0, 13)] . 'aeiou'[mt_rand(0, 4)] . (mt_rand(0, 2) ? '' : 'ngsr'[mt_rand(0, 3)]);
            $this->words[] = $w;
        }
        $pool = [];
        for ($i = 0; $i < 60; $i++) $pool[] = $this->text(90);
        $this->pool = $pool;
        $user = $this->user();
        $scale = (float) getenv('SCALE348');
        $rows = [];
        for ($i = 1; $i <= (int) getenv('PAGES348'); $i++) {
            $page = sprintf('Made-up Page %03d', $i);
            $this->page($page, (string) (100000000000000 + $i));
            $add = function (string $provider, string $key, string $value) use (&$rows, $page, $user) {
                $at = now()->subDays(40)->addSeconds(mt_rand(0, 3000000))->format('Y-m-d H:i:s');
                $rows[] = ['page_name' => $page, 'provider' => $provider, 'key' => $key, 'value' => $value, 'is_secret' => false, 'active' => true,
                    'created_by' => $provider === 'chatbot' ? $user->id : null, 'created_at' => $at, 'updated_at' => $at];
            };
            foreach (['token_status' => 'ok', 'test_psid' => '1234567890123', 'template.shipping' => 'shipping_update', 'flow.shipping.name' => 'Shipping', 'template.shipping.text' => $this->text(400),
                'flow.shipping.options' => $this->list(12), 'field.message.options' => $this->list(12),
                'setup.check' => json_encode(['ok' => true, 'at' => '2026-10-20 10:00:00', 'flow' => ['id' => '5501'], 'field' => ['id' => '7701'], 'names' => ['flow' => 'a', 'field' => 'b']])] as $k => $v) $add('botcake', $k, $v);
            $len = fn (int $n) => (int) max(5, $n * $scale * mt_rand(60, 140) / 100);
            foreach (['item_name_in_jnt_dashboard' => 20, 'price' => 3, 'quantity' => 3] as $k => $n) $add('chatbot', $k, $this->text($n));
            foreach (['main_flow' => 900, 'main_flow_2' => 900, 'fill_up_form' => 350, 'loop_3_form' => 350, 'prompt_1' => 9000, 'prompt_2' => 6000, 'prompt_3' => 4000, 'comment_pm' => 300, 'shop_details' => 250] as $k => $n) $add('chatbot', $k, $this->text($len($n)));
            for ($n = 1; $n <= 3; $n++) $add('chatbot', 'comment_reply_' . $n, $this->text($len(80)));
            for ($n = 1; $n <= 20; $n++) { $add('chatbot', 'seq_' . $n, $this->text($len(450))); $add('chatbot', 'seq_img_' . $n, 'https://example.test/img/' . md5($page . $n) . '.jpg'); }
            for ($n = 1; $n <= 4; $n++) { $add('chatbot', 'after_order_' . $n, $this->text($len(450))); $add('chatbot', 'after_order_img_' . $n, 'https://example.test/ao/' . md5($page . $n) . '.jpg'); }
            for ($n = $i <= 100 ? 1 + intdiv(100 - $i, 20) : 0; $n > 0; $n--) $this->order($page, 'Buyer ' . $n);
        }
        foreach (array_chunk($rows, 100) as $some) DB::table('page_settings')->insert($some);
        $this->assertGreaterThan(100, count($rows));
    }
}
