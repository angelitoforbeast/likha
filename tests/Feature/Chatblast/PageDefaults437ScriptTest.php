<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 437, the browser side in node (tests/js/call-global.cjs): what the editor says a field uses (Overview's Content
 * in use and the field badges) from the site's `default` and `default_since` and the draft value. Without node: skipped.
 */
class PageDefaults437ScriptTest extends TestCase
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

    private function source(array $field, ?string $value): array
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/tests/js/call-global.cjs', 'CbPageEditor', $root . '/public/js/chatbot-page-editor.js']);
        $process->setInput(json_encode([['fn' => 'contentSource', 'args' => [$field, $value]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $out['error'] ?? '');

        return $out['value'];
    }

    public function test_437_7_the_editor_badges_say_own_default_since_or_empty(): void
    {
        $withDefault = ['key' => 'fill_up_form', 'default' => 'Default order form', 'default_since' => '2026-12-20'];
        $this->assertSame(['source' => 'default', 'text' => 'Default · since 2026-12-20'], $this->source($withDefault, ''));
        $this->assertSame(['source' => 'default', 'text' => 'Default · since 2026-12-20'], $this->source($withDefault, "  \n"));
        $this->assertSame(['source' => 'own', 'text' => "Page's own"], $this->source($withDefault, 'Typed in the draft'));
        $this->assertSame(['source' => 'empty', 'text' => 'Empty'], $this->source(['key' => 'loop_3_form', 'default' => null], ''));
        $this->assertSame(['source' => 'own', 'text' => "Page's own"], $this->source(['key' => 'x', 'secret' => true, 'default' => 'D'], ''));
    }
}
