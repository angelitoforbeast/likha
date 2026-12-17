<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\AdGroups;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Pinapatakbo ang buong script ng /chatbot/pages sa Node (tests/js/pages-screen.cjs), sa HTML at sa unang sagot
 * (?first=1) ng totoong server. Ang test ang sumasagot sa bawat request. Walang pinapalitang function ng page.
 */
abstract class PagesScreenTestCase extends ChatblastTestCase
{
    /** Ang mga tulong ng bawat script: S ang screen, at ang mga sagot ng server ay mula sa row na totoong sinagot nito. */
    private const PRELUDE = <<<'JS'
        const {open} = require(HARNESS);
        const fs = require('fs');
        const first = JSON.parse(fs.readFileSync(FIRST, 'utf8'));
        const start = (opts = {}) => open(HTML, opts);
        const out = v => console.log(JSON.stringify(v));
        // A row as the server really sends it, with another name. reply: 'page' or 'ad'.
        const row = (page, reply = 'page', extra = {}) => ({...structuredClone(first.rows.find(r => r.reply === reply)), page, reply, ...extra});
        const list = (...rows) => ({...first, rows: rows.map(r => typeof r === 'string' ? row(r) : r)});
        const stats = (n, ...pages) => Object.fromEntries(pages.map(p => [p, {last_chat: null, today: n}]));
        const good = {status: 'ok', reasons: [], warnings: [], notes: [], content: null, unchecked: 0, checked_at: '2026-10-20 10:00'};
        const bad = {...good, status: 'x', reasons: ['Missing: Price']};
        const all = (v, ...pages) => Object.fromEntries(pages.map(p => [p, v]));
        const ok = n => ({status: 'ok', ad_new: n});
        /** The list is shown, and the parts have been asked for. */
        async function shown(S, ...rows) {
            await S.settle();
            await S.one('/chatbot/data').answer(list(...rows));
            await S.advance(50);
        }
        const part = (S, name) => S.one('/chatbot/data/extra', name);
        /** Good answers for every part; no page is left without a Check. */
        async function ready(S, checks, ...pages) {
            await part(S, 'stats').answer(stats(1, ...pages));
            await part(S, 'checks').answer(checks);
            for (const s of S.open('/chatbot/data/extra', 'new_ads')) await s.answer(Object.fromEntries(s.pages.map(p => [p, ok(0)])));
            await S.advance(50);
        }
        /** What saving one cell (the red bar of a pasted value, or an edit) sends. */
        const saves = S => S.sent.filter(s => s.method === 'POST' && /^\/chatbot\/cells?$/.test(s.path));
        JS;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php', 'database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->actingAs($this->user());
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002'] as $p => $id) {
            $this->page($p, $id);
            app(\App\Services\PageSettings::class)->set($p, 'chatbot', 'price', '100');
        }
        app(AdGroups::class)->setMode('Page Dos', true);
    }

    /** Ang sagot (JSON) ng $script, o isang malinaw na failure. $html: ibang HTML kaysa sa kasalukuyang page (hal. may mutation). */
    protected function screen(string $script, ?string $html = null): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $html ??= $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $files = [];
        foreach (['html' => $html, 'json' => $this->getJson('/chatbot/data?first=1')->assertOk()->getContent()] as $ext => $content) {
            $files[$ext] = tempnam(sys_get_temp_dir(), 'scr') . '.' . $ext;
            file_put_contents($files[$ext], $content);
        }
        $prelude = strtr(self::PRELUDE, ['HARNESS' => json_encode(base_path('tests/js/pages-screen.cjs')), 'FIRST' => json_encode($files['json']), 'HTML' => json_encode($files['html'])]);
        $files['cjs'] = tempnam(sys_get_temp_dir(), 'scr') . '.cjs';
        file_put_contents($files['cjs'], $prelude . "\n(async () => {\n" . $script . "\n})().then(() => process.exit(0), e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $files['cjs']]);
        $p->setTimeout(120);
        $p->run();
        foreach ($files as $f) @unlink($f);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
