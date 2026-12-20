<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 450, the browser side in node (tests/js/call-global.cjs): the Generate form reads the new price shape back into
 * its options (and the old one still), and a change put in from Generate carries its token to Save only while the
 * draft still holds that exact value. Without node: skipped.
 */
class PageGenerate450ScriptTest extends TestCase
{
    private static ?bool $node = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$node === null) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable $e) {
                self::$node = false;
            }
        }
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
    }

    private function call(string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/tests/js/call-global.cjs', 'CbGenerate', $root . '/public/js/chatbot-page-generate.js']);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn . ': ' . ($out['error'] ?? ''));

        return $out['value'];
    }

    public function test_S_450_4_the_generate_form_reads_both_price_shapes_into_its_options(): void
    {
        $want = [['label' => '1 box', 'price' => '499'], ['label' => '2 boxes', 'price' => '899']];
        $this->assertSame($want, $this->call('pricesFrom', '₱499 - 1 box / ₱899 - 2 boxes'));
        $this->assertSame($want, $this->call('pricesFrom', '1 box - 499 / 2 boxes - ₱899'));
        $this->assertSame([['label' => 'Buy 1 Take 1 Promo', 'price' => '1,299']], $this->call('pricesFrom', '₱1,299 - Buy 1 Take 1 Promo'));
        $this->assertSame([], $this->call('pricesFrom', '499'));
        // formFrom (the dialog's form from the page's values) uses it.
        $form = $this->call('formFrom', ['$fn' => 'function (k) { return k === "price" ? "₱499 - 1 box / ₱899 - 2 boxes" : ""; }'], null);
        $this->assertSame($want, $form['prices']);
    }

    public function test_S_450_7_a_change_from_generate_carries_its_token_only_while_the_value_is_unchanged(): void
    {
        $gen = ['value' => 'Prompt from Generate', 'token' => str_repeat('a', 32)];
        $this->assertSame(['value' => 'Prompt from Generate', 'was' => '', 'generate' => str_repeat('a', 32)], $this->call('changeFor', 'Prompt from Generate', '', $gen));
        $this->assertSame(['value' => 'Prompt from Generate, edited', 'was' => ''], $this->call('changeFor', 'Prompt from Generate, edited', '', $gen));
        $this->assertSame(['value' => 'Typed', 'was' => 'Old'], $this->call('changeFor', 'Typed', 'Old', null));
    }
}
