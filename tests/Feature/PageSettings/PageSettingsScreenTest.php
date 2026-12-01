<?php

namespace Tests\Feature\PageSettings;

use App\Models\BotcakePsidImportRun;
use App\Services\PageSettings;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 341 (page): the whole script of /chatblast/page-settings in Node (tests/js/pages-screen.cjs), on the HTML of the real
 * server. No function of the page is replaced. The test answers each request and moves the clock.
 */
class PageSettingsScreenTest extends ChatblastTestCase
{
    private const PRELUDE = <<<'JS'
        const {open} = require(HARNESS);
        const out = v => console.log(JSON.stringify(v));
        const COUNTS = '/chatblast/page-settings/customer-counts', GRID = '/chatblast/page-settings/grid', CELL = '/chatblast/page-settings/cell';
        const start = async (opts = {}) => {
            const S = open(HTML, {marker: 'const POLL_MS', libs: [], path: '/chatblast/page-settings', intervals: true, ...opts});
            await S.settle();
            S.tr = pk => S.q('#grid-table tr[data-pk="' + pk + '"]');
            S.oc = pk => S.tr(pk)?.querySelector('[data-info="oc"]')?.textContent;
            S.sync = pk => S.tr(pk)?.querySelector('[data-info="sync"]')?.textContent;
            S.order = () => S.qa('#grid-table tbody tr[data-pk]').map(tr => tr.attrs['data-pk']);
            S.line = pk => S.qa('tr[data-detail="' + pk + '"] [data-detail-sync] div').find(d => !d.children.length && d.textContent.startsWith('Orders (30 days)'))?.textContent;
            S.c = (pk, key) => S.q('.cell[data-pk="' + pk + '"][data-key="' + key + '"]');
            S.retry = () => S.$('counts-retry');
            S.note = () => [S.$('counts-text')?.textContent, S.retry() && !S.retry().classList.contains('hidden') ? 'Retry' : ''].filter(Boolean).join(' ') || null;
            S.poll = async (data = {}) => { await S.advance(5000); for (const s of S.open(GRID)) await s.answer({cells: [], info: {}, now: '2026-10-20 10:00:05', sync_lock: null, sync_all: null, ...data}); };
            S.asked = () => S.sent.filter(s => s.path === COUNTS).length;
            return S;
        };
        const ok = counts => ({counts});
        const cell = (value, extra = {}) => ({id: 1, value, secret: false, by: 'Ana', at: '2026-10-20 10:00', ts: '2026-10-20 10:00:00', ...extra});
        JS;

    protected bool $withCampaigns = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        $this->actingAs($this->user());
        foreach (['Page Uno' => ['1001', 1], 'Page Dos' => ['1002', 3], 'constructor' => ['1003', 2]] as $p => [$id, $orders]) {
            $this->page($p, $id);
            for (; $orders > 0; $orders--) $this->order($p, 'Buyer');
        }
        BotcakePsidImportRun::create(['status' => 'done', 'source' => 'api', 'page_name' => 'Page Uno', 'stop_reason' => 'end']);
    }

    public function test_S_341_2_1_a_page_whose_name_is_only_digits_gets_its_number(): void
    {
        $this->order('2026', 'Buyer'); // no settings: the server sends its key as a number
        $r = $this->screen("const S = await start(); const a = S.oc('2026'); await S.one(COUNTS).answer(ok({'2026': 4})); out([a, S.oc('2026')]);");
        $this->assertSame(['1 / loading…', '1 / 4'], $r);
    }

    /** The JSON that $script prints, or a clear failure. */
    private function screen(string $script): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $html = sys_get_temp_dir() . '/screen341-' . bin2hex(random_bytes(8)) . '.html';
        $js = $html . '.cjs';
        file_put_contents($html, $this->get('/chatblast/page-settings')->assertOk()->getContent());
        $prelude = strtr(self::PRELUDE, ['HARNESS' => json_encode(base_path('tests/js/pages-screen.cjs')), 'HTML' => json_encode($html)]);
        file_put_contents($js, $prelude . "\n(async () => {\n" . $script . "\n})().then(() => process.exit(0), e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $js]);
        $p->setTimeout(120);
        $p->run();
        @unlink($html);
        @unlink($js);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- S-341.2 ----

    public function test_S_341_2_1_the_table_is_drawn_with_loading_and_the_numbers_come_later(): void
    {
        $r = $this->screen(<<<'JS'
            const S = await start();
            const drawn = [S.order(), S.asked(), S.one(COUNTS).method, S.one(COUNTS).url];
            S.tr('page uno').querySelector('.toggle').click();
            const before = [S.oc('page dos'), S.oc('page uno'), S.oc('constructor'), S.line('page uno'), S.note()];
            await S.one(COUNTS).answer(ok({'page dos': 12345, 'page uno': 7}));
            await S.advance(60000);
            out({drawn, before, after: [S.oc('page dos'), S.oc('page uno'), S.oc('constructor'), S.line('page uno'), S.note()], asked: S.asked(), errors: S.clock.errors.length + S.rejections.length});
            JS);
        $this->assertSame([['page dos', 'constructor', 'page uno'], 1, 'GET', url('/chatblast/page-settings/customer-counts')], $r['drawn']);
        $this->assertSame(['3 / loading…', '1 / loading…', '2 / loading…', 'Orders (30 days): 1 · Customers: loading…', null], $r['before']);
        $this->assertSame(['3 / 12345', '1 / 7', '2 / 0', 'Orders (30 days): 1 · Customers: 7', null], $r['after'], 'a page that isn\'t in the answer has none');
        $this->assertSame([1, 0], [$r['asked'], $r['errors']]);
    }

    public function test_S_341_2_2_a_failed_load_says_unavailable_and_retry_gets_the_numbers(): void
    {
        $r = $this->screen(<<<'JS'
            const res = {};
            const fails = {
                'HTTP 503': s => s.answer({error: 'x'}, 503), 'HTTP 504 without JSON': s => s.answer(undefined, 504), 'HTTP 429': s => s.answer({message: 'Too Many Attempts.'}, 429),
                'signed out': s => s.answer({message: 'Unauthenticated.'}, 401), 'the sign-in page': s => s.answer(undefined), 'no connection': s => s.fail(),
                'no counts': s => s.answer({}), 'a list': s => s.answer(ok([])), 'null': s => s.answer(null), 'counts null': s => s.answer(ok(null)),
                'not a number': s => s.answer(ok({'page dos': '5'})), 'null number': s => s.answer(ok({'page dos': null})), 'below 0': s => s.answer(ok({'page dos': -1})),
            };
            for (const [name, fail] of Object.entries(fails)) {
                const S = await start();
                S.tr('page uno').querySelector('.toggle').click();
                await fail(S.one(COUNTS));
                await S.advance(120000); // not tried again by itself
                const failed = [S.oc('page dos'), S.line('page uno'), S.note(), S.asked()];
                S.retry().focus();
                S.retry().click();
                S.retry().click(); // a double click sends one request
                await S.settle();
                const again = [S.oc('page dos'), S.asked(), S.open(COUNTS).length, S.document.activeElement === S.retry()];
                await S.one(COUNTS).answer(ok({'page dos': 5}));
                const after = [S.oc('page dos'), S.oc('page uno'), S.note(), S.document.activeElement === S.retry()];
                S.retry().blur();
                await S.advance(500);
                res[name] = {failed, again, after, left: S.note()};
            }
            out(res);
            JS);
        $this->assertCount(13, $r);
        foreach ($r as $name => $x) {
            $this->assertSame(['3 / unavailable', 'Orders (30 days): 1 · Customers: unavailable', 'Customers: unavailable Retry', 1], $x['failed'], $name);
            $this->assertSame(['3 / loading…', 2, 1, true], $x['again'], $name . ': the focus stays on Retry');
            $this->assertSame(['3 / 5', '1 / 0', 'Customers: loaded Retry', true], $x['after'], $name . ': the answer doesn\'t take the focus');
            $this->assertNull($x['left'], $name);
        }
    }

    public function test_S_341_2_2_a_request_without_an_answer_stops_after_90_seconds(): void
    {
        $r = $this->screen(<<<'JS'
            const S = await start();
            await S.advance(89999);
            const before = [S.oc('page dos'), S.one(COUNTS).aborted];
            const first = S.one(COUNTS);
            await S.advance(1);
            const failed = [S.oc('page dos'), S.note(), first.aborted];
            S.retry().click();
            await S.settle();
            await S.one(COUNTS).answer(ok({'page dos': 5}));
            await S.advance(90000);
            out({before, failed, after: [S.oc('page dos'), S.note()]});
            JS);
        $this->assertSame(['3 / loading…', false], $r['before']);
        $this->assertSame(['3 / unavailable', 'Customers: unavailable Retry', true], $r['failed']);
        $this->assertSame(['3 / 5', null], $r['after'], 'the old time limit doesn\'t touch the answered one');
    }

    public function test_S_341_2_3_pending_is_asked_again_every_5_seconds_at_most_24_times(): void
    {
        $r = $this->screen(<<<'JS'
            const S = await start();
            await S.one(COUNTS).answer({pending: true}, 202);
            await S.advance(4999);
            const wait = [S.asked(), S.oc('page dos')];
            await S.advance(1);
            const second = S.asked();
            await S.one(COUNTS).answer(ok({'page dos': 9}));
            const done = [S.oc('page dos'), S.note()];

            const T = await start();
            let answered = 0;
            for (let i = 0; i < 60; i++) {
                for (const s of T.open(COUNTS)) { answered++; await s.answer({pending: true}, 202); }
                await T.advance(5000);
            }
            const gaveUp = [answered, T.asked(), T.oc('page dos'), T.note()];
            T.retry().click();
            await T.settle();
            await T.one(COUNTS).answer({pending: true}, 202);
            out({wait, second, done, gaveUp, again: [T.asked(), T.oc('page dos')]});
            JS);
        $this->assertSame([1, '3 / loading…'], $r['wait']);
        $this->assertSame(2, $r['second']);
        $this->assertSame(['3 / 9', null], $r['done']);
        $this->assertSame([25, 25, '3 / unavailable', 'Customers: unavailable Retry'], $r['gaveUp'], 'the first request and 24 more');
        $this->assertSame([26, '3 / loading…'], $r['again'], 'Retry starts again');
    }

    public function test_S_341_2_4_edits_search_filters_polls_and_the_order_work_while_the_counts_load_or_failed(): void
    {
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const state of ['loading', 'failed']) {
                const S = await start();
                if (state === 'failed') await S.one(COUNTS).answer({}, 503);
                const order = S.order();
                S.c('page uno', 'botcake.flow.shipping');
                S.c('page uno', 'botcake.token').click();
                const input = S.document.activeElement;
                S.type(input, 'tok-new');
                S.key(input, 'Enter');
                await S.settle();
                const save = S.one(CELL);
                await save.answer({status: 'saved', cell: cell('••••-new', {secret: true})});
                const saved = [save.body, S.c('page uno', 'botcake.token').textContent.includes('••••-new')];
                S.type(S.$('filter'), 'UNO');
                const search = S.order();
                S.type(S.$('filter'), '');
                S.q('[data-chip="invalid"]').click();
                const invalid = S.order();
                S.q('[data-chip="all"]').click();
                await S.poll({cells: [{page: 'page dos', name: 'Page Dos', key: 'botcake.token_status', cell: cell('invalid 2026-10-20 10:00')}]});
                const polled = S.c('page dos', 'botcake.token_status').textContent;
                S.q('[data-chip="invalid"]').click();
                res[state] = {order, saved, search, invalid, polled, filtered: S.order(), chips: S.q('[data-chip="all"]').textContent, counts: S.oc('page dos'), errors: S.clock.errors.length + S.rejections.length};
            }
            out(res);
            JS);
        foreach ($r as $state => $x) {
            $this->assertSame(['page dos', 'constructor', 'page uno'], $x['order'], $state);
            $this->assertSame([['page_name' => 'Page Uno', 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok-new', 'is_secret' => true], true], $x['saved'], $state);
            $this->assertSame([['page uno'], [], ['page dos']], [$x['search'], $x['invalid'], $x['filtered']], $state);
            $this->assertStringContainsString('invalid 2026-10-20', $x['polled']);
            $this->assertSame(['Pages 3', $state === 'failed' ? '3 / unavailable' : '3 / loading…', 0], [$x['chips'], $x['counts'], $x['errors']]);
        }
    }

    // ---- S-341.6 ----

    public function test_S_341_6_1_a_late_answer_never_replaces_a_newer_answer_or_number(): void
    {
        $r = $this->screen(<<<'JS'
            // The first request reaches its time limit, but its answer still comes (ignoreAbort), before and after the newer one's.
            const res = [];
            for (const late of ['before', 'after']) {
                const S = await start({ignoreAbort: true});
                const first = S.one(COUNTS);
                await S.advance(90000);
                const failed = S.oc('page dos');
                S.retry().click();
                await S.settle();
                const second = S.open(COUNTS).find(s => s !== first);
                if (late === 'before') await first.answer(ok({'page dos': 1}));
                const between = S.oc('page dos');
                await second.answer(ok({'page dos': 2}));
                if (late === 'after') await first.answer(ok({'page dos': 1}));
                await S.advance(10000);
                res.push([failed, between, S.oc('page dos'), S.note(), S.open(COUNTS).length]);
            }
            // A poll of the old code (during a release) has a newer number: the late answer doesn't replace it.
            const S = await start();
            await S.poll({info: {'page dos': {customers: 50, last_sync: null}}});
            const polled = S.oc('page dos');
            await S.one(COUNTS).answer(ok({'page dos': 3, 'page uno': 4}));
            out({res, poll: [polled, S.oc('page dos'), S.oc('page uno')]});
            JS);
        $this->assertSame([
            ['3 / unavailable', '3 / loading…', '3 / 2', null, 0],
            ['3 / unavailable', '3 / loading…', '3 / 2', null, 0],
        ], $r['res']);
        $this->assertSame(['3 / 50', '3 / 50', '1 / 4'], $r['poll']);
    }

    public function test_S_341_6_1_a_row_added_since_the_request_gets_its_number_from_a_new_one(): void
    {
        $r = $this->screen(<<<'JS'
            const add = async (S, key, name) => {
                S.$('add-page').page_name = {value: name};
                S.fire(S.$('add-page'), 'submit');
                await S.settle();
                await S.one('/chatblast/page-settings/page-check').answer({key, name, in_orders: true});
            };
            const S = await start();
            await add(S, 'page bago', 'Page Bago');                                                                     // + Page
            await S.poll({cells: [{page: 'page poll', name: 'Page Poll', key: 'botcake.page_id', cell: cell('9')}]}); // another person's page
            await S.advance(1000);
            const loading = [S.oc('page bago'), S.oc('page poll'), S.asked()];
            await S.one(COUNTS).answer(ok({'page dos': 5, 'page bago': 1, 'page poll': 2})); // asked before both were added
            const between = [S.oc('page dos'), S.oc('page bago'), S.oc('page poll'), S.asked()];
            await S.one(COUNTS).answer(ok({'page dos': 6, 'page bago': 10}));
            await S.advance(30000);
            for (const s of S.open(GRID)) await s.answer({cells: [], info: {}, now: '2026-10-20 10:00:05', sync_lock: null, sync_all: null});
            const after = [S.oc('page dos'), S.oc('page bago'), S.oc('page poll'), S.asked()];
            // A row added when every number is known asks once.
            await add(S, 'page huli', 'Page Huli');
            await S.advance(1000);
            const late = [S.oc('page huli'), S.oc('page dos'), S.asked()];
            await S.one(COUNTS).answer({}, 503);
            const failed = [S.oc('page huli'), S.oc('page dos'), S.note()];
            // After a failure a new row doesn't ask by itself.
            await add(S, 'page last', 'Page Last');
            await S.advance(30000);
            out({loading, between, after, late, failed, last: [S.oc('page last'), S.asked()]});
            JS);
        $this->assertSame(['0 / loading…', '0 / loading…', 1], $r['loading']);
        $this->assertSame(['3 / 5', '0 / loading…', '0 / loading…', 2], $r['between']);
        $this->assertSame(['3 / 6', '0 / 10', '0 / 0', 2], $r['after']);
        $this->assertSame(['0 / loading…', '3 / 6', 3], $r['late'], 'known numbers stay while it asks');
        $this->assertSame(['0 / unavailable', '3 / 6', 'Customers: unavailable Retry'], $r['failed'], 'and after a failure');
        $this->assertSame(['0 / unavailable', 3], $r['last']);
    }

    public function test_S_341_6_2_an_answer_or_failure_changes_only_the_count_texts(): void
    {
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const [name, answer] of Object.entries({ok: s => s.answer(ok({'page dos': 5, 'page uno': 6})), failed: s => s.answer({}, 503)})) {
                const S = await start();
                S.tr('page uno').querySelector('.toggle').click();
                S.type(S.$('filter'), 'page');
                S.q('[data-chip="orders"]').click();
                S.$('grid').scrollTop = 321;
                S.c('page uno', 'botcake.page_id').click();
                const input = S.document.activeElement;
                S.type(input, 'half typed');
                const nodes = () => S.qa('#grid-table *');
                const before = nodes(), texts = new Map(before.map(n => [n, n.children.length ? null : n.textContent]));
                await answer(S.one(COUNTS));
                const now = nodes();
                const changed = now.filter(n => texts.get(n) !== (n.children.length ? null : n.textContent)).map(n => n.attrs['data-info'] || ('data-counts' in n.attrs ? 'detail' : n.tagName));
                const same = now.length === before.length && now.every((n, i) => n === before[i]);
                res[name] = {same, changed, focus: S.document.activeElement === input && input.isConnected, value: input.value, scroll: S.$('grid').scrollTop,
                    order: S.order(), q: S.$('filter').value, chip: S.q('[data-chip="orders"]').getAttribute('aria-pressed'), sent: S.sent.filter(s => s.method === 'POST').length,
                    oc: S.oc('page uno'), line: S.line('page uno')};
                S.key(input, 'Enter');
                await S.settle();
                res[name].saved = S.one(CELL).body.value;
            }
            out(res);
            JS);
        foreach ($r as $name => $x) {
            $this->assertTrue($x['same'], $name . ': the same elements, none drawn again');
            sort($x['changed']);
            $this->assertSame(['detail', 'oc', 'oc'], $x['changed'], $name);
            $this->assertSame([true, 'half typed', 321, ['page dos', 'page uno'], 'page', 'true', 0, 'half typed'],
                [$x['focus'], $x['value'], $x['scroll'], $x['order'], $x['q'], $x['chip'], $x['sent'], $x['saved']], $name);
        }
        $this->assertSame(['1 / 6', 'Orders (30 days): 1 · Customers: 6'], [$r['ok']['oc'], $r['ok']['line']]);
        $this->assertSame(['1 / unavailable', 'Orders (30 days): 1 · Customers: unavailable'], [$r['failed']['oc'], $r['failed']['line']]);
    }

    public function test_S_341_6_2_an_answer_keeps_the_focus_on_a_button_of_the_table(): void
    {
        // No cell is open here, so a redraw wouldn't be delayed.
        $r = $this->screen(<<<'JS'
            const res = [];
            for (const answer of [s => s.answer(ok({'page uno': 6})), s => s.answer({}, 503)]) {
                const S = await start();
                const button = S.tr('page uno').querySelector('.toggle');
                button.focus();
                const before = S.qa('#grid-table *');
                await answer(S.one(COUNTS));
                const now = S.qa('#grid-table *');
                res.push([S.document.activeElement === button && button.isConnected, now.length === before.length && now.every((n, i) => n === before[i]), S.oc('page uno')]);
            }
            out(res);
            JS);
        $this->assertSame([[true, true, '1 / 6'], [true, true, '1 / unavailable']], $r);
    }

    public function test_S_341_6_2_an_answer_that_comes_during_a_delayed_redraw_is_in_it(): void
    {
        $r = $this->screen(<<<'JS'
            const S = await start();
            S.c('page uno', 'botcake.page_id').click();
            const input = S.document.activeElement;
            await S.poll({cells: [{page: 'page poll', name: 'Page Poll', key: 'botcake.page_id', cell: cell('9')}]}); // drawn after the edit
            await S.one(COUNTS).answer(ok({'page dos': 5}));
            const during = [S.oc('page dos'), S.tr('page poll') === null, S.document.activeElement === input];
            S.key(input, 'Escape');
            await S.settle();
            out({during, after: [S.oc('page dos'), S.oc('page poll')]});
            JS);
        $this->assertSame(['3 / 5', true, true], $r['during']);
        $this->assertSame(['3 / 5', '0 / loading…'], $r['after']);
    }

    public function test_S_341_6_3_a_poll_updates_the_sync_details_and_keeps_the_known_count(): void
    {
        $r = $this->screen(<<<'JS'
            const run = {dates: 'Okt 19', failed: true, at: '2026-10-20 11:22', status: 'failed', stop_reason: null, kind: 'by date', new: 3, updated: 0, matched: 0, ad_filled: 0, error: 'down'};
            const info = {'page uno': {last_sync: run, next: {kind: 'window', label: 'window (45 days, full)'}}};
            const res = {};
            for (const state of ['loading', 'known', 'failed']) {
                const S = await start();
                S.tr('page uno').querySelector('.toggle').click();
                if (state === 'known') await S.one(COUNTS).answer(ok({'page uno': 7}));
                if (state === 'failed') await S.one(COUNTS).answer({}, 503);
                await S.poll({info});
                await S.poll({info});
                res[state] = {sync: S.sync('page uno'), oc: S.oc('page uno'), line: S.line('page uno'), asked: S.asked(), failedChip: S.q('[data-chip="failed"]').textContent};
            }
            out(res);
            JS);
        foreach (['loading' => 'loading…', 'known' => '7', 'failed' => 'unavailable'] as $state => $count) {
            $this->assertSame(['Last sync: Okt 19 · 11:22next: window (45 days, full)', '1 / ' . $count, 'Orders (30 days): 1 · Customers: ' . $count, 1, 'Last sync failed 1'],
                array_values($r[$state]), $state);
        }
    }

    // ---- S-341.8 (amendment 1) ----

    /** What the server really answers when the route is missing, and over the limit. */
    public static function refusals(): array
    {
        return ['the route is not loaded' => ['missing', 404], 'over the limit' => ['limit', 429]];
    }

    #[DataProvider('refusals')]
    public function test_S_341_8_4_the_real_404_or_429_says_unavailable_and_the_rest_works(string $case, int $status): void
    {
        if ($case === 'missing') {
            $routes = new RouteCollection;
            foreach (Route::getRoutes()->getRoutes() as $route) if ($route->getName() !== 'page-settings.customer-counts') $routes->add($route);
            Route::setRoutes($routes);
        } else {
            for ($i = 0; $i < 60; $i++) $this->getJson('/chatblast/page-settings/customer-counts')->assertOk();
        }
        $body = $this->getJson('/chatblast/page-settings/customer-counts')->assertStatus($status)->getContent();

        $r = $this->screen('const BODY = ' . $body . ', STATUS = ' . $status . ";\n" . <<<'JS'
            const S = await start();
            S.tr('page uno').querySelector('.toggle').click();
            const url = S.one(COUNTS).url;
            await S.one(COUNTS).answer(BODY, STATUS);
            await S.advance(60000);
            const failed = [S.oc('page dos'), S.line('page uno'), S.note(), S.asked()];
            const order = S.order();
            S.c('page uno', 'botcake.token').click();
            const input = S.document.activeElement;
            S.type(input, 'tok-new');
            S.key(input, 'Enter');
            await S.settle();
            await S.one(CELL).answer({status: 'saved', cell: cell('••••-new', {secret: true})});
            const saved = S.c('page uno', 'botcake.token').textContent.includes('••••-new');
            S.type(S.$('filter'), 'UNO');
            const search = S.order();
            S.type(S.$('filter'), '');
            for (const s of S.open(GRID)) await s.answer({cells: [], info: {}, now: '2026-10-20 10:00:05', sync_lock: null, sync_all: null});
            await S.poll({cells: [{page: 'page dos', name: 'Page Dos', key: 'botcake.token_status', cell: cell('invalid 2026-10-20 10:00')}]});
            const polled = S.q('[data-chip="invalid"]').textContent;
            S.retry().click();
            await S.settle();
            const again = S.asked();
            await S.one(COUNTS).answer(ok({'page dos': 5})); // the route is there now, or the minute is over
            out({url, failed, order, saved, search, polled, again, after: [S.oc('page dos'), S.oc('page uno'), S.note()], errors: S.clock.errors.length + S.rejections.length});
            JS);
        $this->assertSame(url('/chatblast/page-settings/customer-counts'), $r['url']);
        $this->assertSame(['3 / unavailable', 'Orders (30 days): 1 · Customers: unavailable', 'Customers: unavailable Retry', 1], $r['failed']);
        $this->assertSame([['page dos', 'constructor', 'page uno'], true, ['page uno'], 'Token invalid 1'], [$r['order'], $r['saved'], $r['search'], $r['polled']]);
        $this->assertSame([2, ['3 / 5', '1 / 0', null], 0], [$r['again'], $r['after'], $r['errors']]);
    }

    public function test_S_341_the_search_from_a_link_and_a_page_without_rows_work(): void
    {
        $r = $this->screen(<<<'JS'
            const S = await start({search: '?q=page%20uno'});
            const before = [S.order(), S.oc('page uno'), S.line('page uno'), S.asked()];
            await S.one(COUNTS).answer(ok({'page uno': 7}));
            out({before, after: [S.oc('page uno'), S.line('page uno')]});
            JS);
        $this->assertSame([['page uno'], '1 / loading…', 'Orders (30 days): 1 · Customers: loading…', 1], $r['before']);
        $this->assertSame(['1 / 7', 'Orders (30 days): 1 · Customers: 7'], $r['after']);

        \App\Models\PageSetting::query()->update(['active' => false]);
        \App\Models\MacroOutput::query()->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame([0, [], null], $this->screen("const S = await start(); out([S.asked(), S.order(), S.note()]);"), 'no rows: nothing is asked');
        $this->assertNull(app(PageSettings::class)->get('Page Uno', 'botcake', 'page_id'));
    }
}
