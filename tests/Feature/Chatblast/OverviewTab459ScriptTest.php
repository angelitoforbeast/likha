<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 459, in node: the page editor's Overview tab renders. The real editor (chatbot-pages-ui.js, chatbot-paste.js,
 * chatbot-page-editor.js) is mounted on a stub page whose API answers one page; the Overview's Flow card shows what the
 * page runs (flowInUseLine, spec 441-4), with page.flow_in_use set and null. Before 459 the line called a bare esc()
 * that only exists inside mount(): "esc is not defined" and a blank tab. Without node every test is skipped.
 */
class OverviewTab459ScriptTest extends TestCase
{
    private const SCRIPTS = ['chatbot-pages-ui.js', 'chatbot-paste.js', 'chatbot-page-editor.js'];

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
        if (! self::$node) {
            $this->markTestSkipped('skipped: node not found');
        }
    }

    /** Mounts the editor on #overview with $page merged into a minimal page answer; returns ['html' => ..., 'error' => ...]. */
    private function renderOverview(array $page): array
    {
        $root = dirname(__DIR__, 3);
        $driver = sys_get_temp_dir().DIRECTORY_SEPARATOR.'overview-459-'.getmypid().'.cjs';
        file_put_contents($driver, <<<'JS'
const fs = require('fs');
const [, , dataJson, ...scripts] = process.argv;
let error = null;
process.on('uncaughtException', (e) => { error = String((e && e.message) || e); });
process.on('unhandledRejection', (e) => { error = String((e && e.message) || e); });
const el = () => ({ dataset: {}, style: {}, addEventListener() {}, removeEventListener() {}, querySelectorAll: () => [], querySelector: () => null,
  closest: () => null, contains: () => false, scrollTop: 0, classList: { toggle() {}, add() {}, remove() {} } });
global.window = global;
global.location = { hash: '#overview', search: '' };
global.history = { replaceState() {} };
global.document = Object.assign(el(), { getElementById: () => null, activeElement: null, scrollingElement: el(), body: el(), createElement: el, documentElement: el() });
global.getComputedStyle = () => ({});
global.addEventListener = () => {};
global.removeEventListener = () => {};
for (const f of scripts) (0, eval)(fs.readFileSync(f, 'utf8'));
const data = JSON.parse(fs.readFileSync(dataJson, 'utf8'));
window.CbUi.makeApi = () => () => Promise.resolve({ ok: true, status: 200, data });
const root = el();
let html = '';
Object.defineProperty(root, 'innerHTML', { set(v) { html = v; }, get() { return html; } });
root.dataset = { api: '/x', page: 'P', listUrl: '/l', tableUrl: '/t' };
try { window.CbPageEditor.mount(root); } catch (e) { error = String((e && e.message) || e); }
setTimeout(() => { process.stdout.write(JSON.stringify({ html, error })); }, 20);
JS);
        $data = [
            'page' => array_merge([
                'page' => 'P', 'page_id' => '1', 'active' => true, 'provider' => 'botcake', 'replies_via' => 'Botcake', 'bot_type' => 'Botcake',
                'flow' => null, 'flow_text' => null, 'flow_in_use' => null, 'status' => ['count' => 0], 'team' => null, 'today' => 0,
                'edited' => null, 'connected' => ['Botcake'], 'ai' => null, 'reply_mode' => 'page', 'can_set_up' => true,
                'page_type' => 'orders', 'booking_services' => [],
            ], $page),
            'fields' => [['key' => 'x', 'label' => 'X', 'group' => 'overview', 'kind' => 'short', 'editable' => true, 'max' => 100, 'value' => '']],
            'groups' => [], 'page_types' => ['orders' => 'Orders', 'appointments' => 'Appointments'], 'flows' => ['A'],
            'providers' => ['botcake' => 'Botcake'], 'row_columns' => [], 'pages' => [], 'followup_timing' => [],
        ];
        $json = sys_get_temp_dir().DIRECTORY_SEPARATOR.'overview-459-'.getmypid().'.json';
        file_put_contents($json, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $process = new Process(['node', $driver, $json, ...array_map(fn ($s) => $root.'/public/js/'.$s, self::SCRIPTS)]);
        $process->run();
        @unlink($driver);
        @unlink($json);
        $this->assertTrue($process->isSuccessful(), 'node: '.trim($process->getErrorOutput()));

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_459_1_the_overview_tab_renders_with_an_own_flow_and_escapes_its_name(): void
    {
        $r = $this->renderOverview(['flow' => 'Orders <X>', 'flow_in_use' => [
            'source' => 'own', 'flow_id' => 7, 'name' => 'Orders <X>', 'from_default' => ['type' => 'orders', 'type_label' => 'Orders', 'on' => '2026-12-20'],
        ]]);

        $this->assertNull($r['error'], 'rendering the Overview threw: '.$r['error']);
        $this->assertStringContainsString('How this page runs', $r['html']);
        $this->assertStringContainsString('<p data-flow-in-use="own" class="mt-2 inline-flex', $r['html']);
        $this->assertStringContainsString('>Own flow: Orders &lt;X&gt; · from the default on 2026-12-20</p>', $r['html']);
        $this->assertStringNotContainsString('Orders <X>', $r['html']);
    }

    public function test_459_1_the_overview_tab_renders_with_no_flow_in_use(): void
    {
        $r = $this->renderOverview(['flow_in_use' => null]);

        $this->assertNull($r['error'], 'rendering the Overview threw: '.$r['error']);
        $this->assertStringContainsString('How this page runs', $r['html']);
        $this->assertStringContainsString('<p data-flow-in-use="none" class="mt-2 inline-flex', $r['html']);
        $this->assertStringContainsString('>No flow</p>', $r['html']);
    }
}
