<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\Chatbot\AdGroups;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 348, amendment 1: the same made-up pages for the server and the screen tests. The standard is the old grid class
 * (OldPageSettingsGrid) and a copy of the old page (fixtures/348-old-page.blade.php).
 */
abstract class PageSettingsValuesCase extends ChatblastTestCase
{
    protected const PAGE = '/chatblast/page-settings';
    protected const URL = '/chatblast/page-settings/values';
    protected const OLD_PAGE = __DIR__ . '/fixtures/348-old-page.blade.php';
    protected const OLD_PAGE_BLOB = '3cc75c95533d2760e19a3d883a353371bc64d1ac'; // git's hash of the page on 2478e99f

    protected bool $withCampaigns = false;
    protected string $long;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        $this->actingAs($this->user());
        $this->long = 'PROMPT START ' . str_repeat("Hello po Ma'am/Sir, \"₱499\" <b>COD</b> & Ñ 😊\n", 120) . 'PROMPT END';
    }

    protected function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    /** A row as it's stored, with no clean-up of its page name. */
    protected function raw(string $page, string $key, string $value, array $extra = []): int
    {
        return DB::table('page_settings')->insertGetId($extra + ['page_name' => $page, 'provider' => 'chatbot', 'key' => $key, 'value' => $value, 'is_secret' => false,
            'active' => true, 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Every kind of page and cell. */
    protected function pages(): void
    {
        $s = $this->settings();
        $me = Auth::id();
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Página Ñ' => '1007', '2026' => '1008', 'constructor' => '1009'] as $p => $id) $this->page((string) $p, $id);
        $this->page('Page Hindi Pa', '1010', [], false);
        foreach (['Page Uno', 'Page Dos', 'Página Ñ', '2026', 'constructor'] as $p) {
            $s->set($p, 'chatbot', 'prompt_1', $this->long . ' of ' . $p, false, $me);
            $s->set($p, 'chatbot', 'seq_1', 'Seq 1 text of ' . $p, false, $me);
        }
        $this->travel(5)->minutes();
        $s->set('Page Uno', 'chatbot', 'hidden_code', 'chatbot-secret-9876', true, $me);
        $s->set('Page Uno', 'chatbot', 'auto_switch', 'AUTO text of Page Uno', false, null, true);
        $s->set('Page Dos', 'chatbot', 'auto_switch', 'AUTO text of Page Dos', false, null, true);
        $s->set('Page Uno', 'chatbot', 'seq_2', 'old seq 2', false, $me);
        $s->set('Page Uno', 'chatbot', 'seq_2', 'Seq 2 text of Page Uno', false, $me);
        $s->set('Page Dos', 'chatbot', 'active', '1', false, null, true); // read-only
        $s->set('Page Uno', 'sms', 'sender', 'UNO', false, $me);
        $s->set('Page Uno', 'my_own', 'secret_key', 'custom-secret-5555', true, $me);
        $s->set('Page Uno', 'forbeast', 'token', 'forbeast-token-wxyz', true, $me);
        $s->set('Page Uno', 'forbeast', 'webhook_secret', 'webhook-secret-abcd', true, null, true);
        $s->set('Page Uno', 'botcake', 'flow.broadcast', '77', false, $me);
        $s->set('Page Uno', 'botcake', 'flow.broadcast.name', \App\Services\BotcakeFlowNames::REMOVED, false, null, true);
        $s->set('Page Uno', 'botcake', 'template.shipping', 'shipping', false, $me);
        $s->set('Page Uno', 'botcake', 'template.shipping.text', 'Hi {{1}}, thank you', false, null, true);
        foreach (['Page Uno', 'Page Dos'] as $p) {
            foreach (['flow.shipping.options' => '5501', 'field.message.options' => '7701'] as $k => $id) {
                $s->set($p, 'botcake', $k, json_encode([['id' => $id, 'name' => 'Listed ' . $id, 'candidate' => true, 'recommended' => true], ['id' => '56', 'name' => 'Other item', 'candidate' => false]]), false, null, true);
            }
        }
        $s->set('Page Dos', 'botcake', 'setup.check', json_encode(['ok' => false, 'x' => ['No flow named that'], 'at' => '2026-10-20 10:00:00']), false, null, true);
        $s->set('Page Bot Lang', 'chatbot', 'seq_1', 'Only the bot', false, $me); // only left-out settings
        $s->set('Page Walang Bot', 'sms', 'sender', 'DOS', false, $me);           // no chatbot settings
        $s->set(ChatblastSetupCheck::ALL_PAGE, 'chatbot', 'prompt_1', 'ALL PAGE text', false, null, true);
        $this->raw('Page Grupo Lang', 'g1.note', 'AD GROUP text', ['provider' => AdGroups::PROVIDER]);
        $this->raw('Page Uno', 'g1.note', 'AD GROUP text', ['provider' => AdGroups::PROVIDER]);

        // Odd spellings. The first ones are one page, as in the grid; the next ones are pages of their own.
        $this->raw('Page Tres', 'seq_1', 'Tres seq 1');
        $this->raw('  PAGE   tres ', 'seq_2', 'Tres seq 2');
        $this->raw("Page\u{00A0}Tres", 'seq_3', 'Tres seq 3');
        $this->raw("page\ttres", 'seq_4', 'Tres seq 4');
        $this->raw('PÁGINA ñ', 'seq_2', 'Second text of the accented page');
        $this->raw('Pagina N', 'seq_1', 'Another page, with no accents');
        $this->raw('Page  Iba', 'seq_1', 'A different page with two spaces');
        $this->raw('50%_off \\ shop', 'seq_1', 'Wildcards are plain text');
        $this->raw('Page Uno 2', 'seq_1', 'A longer name');
        $this->raw('Page Blanko', 'seq_1', '');
        $this->raw('Page Doble', 'seq_1', 'the older active row');
        $this->raw('Page Doble', 'seq_1', 'the newer active row');
        // Laravel trims these names in a request, so they'd be found as another page.
        $this->raw("\u{00A0}Page Uno", 'seq_1', 'Starts with a non-breaking space');
        $this->raw("\u{200B}Page Dos", 'seq_1', 'Starts with an invisible character');
        $this->raw('Page Patay', 'seq_1', 'INACTIVE text', ['active' => false, 'replaced_at' => now()]);

        foreach (['Page Dos' => 3, ' page  dos ' => 1, 'PAGE UNO' => 2, 'Page Orders Lang' => 5, 'Página Ñ' => 1] as $p => $n) {
            for (; $n > 0; $n--) $this->order($p, 'Buyer ' . $n);
        }
        $this->travel(5)->minutes();
    }

    /** The old grid, without its customer numbers (spec 341). */
    protected function oldGrid(): array
    {
        $grid = app(OldPageSettingsGrid::class)->build();
        foreach ($grid['rows'] as &$row) unset($row['info']['customers']);

        return $grid;
    }

    /** The first data in the page's HTML. */
    protected static function firstData(string $html): array
    {
        self::assertSame(1, preg_match('/^    const initial = (.*);$/m', $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** The old page, with the data that today's controller gives a page. */
    protected function oldPage(): string
    {
        $file = file_get_contents(self::OLD_PAGE);
        $this->assertSame(self::OLD_PAGE_BLOB, sha1('blob ' . strlen($file) . "\0" . $file), 'the old page is the page of 2478e99f');
        $data = $this->get(self::PAGE)->assertOk()->original->getData();

        return view()->file(self::OLD_PAGE, $data)->render();
    }

    protected static function isLeftOut(string $full): bool
    {
        return str_starts_with($full, 'chatbot.');
    }

    /** The pages that a request can't name: they keep all their values. */
    protected const KEPT = [' page uno', "\u{200B}page dos"];
}
