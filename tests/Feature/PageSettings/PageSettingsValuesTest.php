<?php

namespace Tests\Feature\PageSettings;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\PageSetting;
use App\Services\BotcakeSyncAll;
use App\Services\PageSettingsGrid;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Spec 348, amendment 1 (server): the first data without the chatbot values, and the request for one page's values.
 */
class PageSettingsValuesTest extends PageSettingsValuesCase
{
    private function values(mixed $page)
    {
        return $this->getJson(self::URL . '?' . http_build_query(['page_name' => $page]));
    }

    // ---- item 1: the first data ----

    public function test_A1_1_the_first_data_is_the_old_grid_without_the_chatbot_values(): void
    {
        $this->pages();
        $old = $this->oldGrid();
        $html = $this->get(self::PAGE)->assertOk()->getContent();

        $left = $kept = 0;
        $want = $old;
        foreach ($want['rows'] as &$row) {
            foreach ($row['cells'] as $full => &$cell) {
                if (self::isLeftOut($full)) {
                    if (in_array($row['key'], self::KEPT, true)) { $kept++; continue; }
                    $left++;
                    $cell = ['by' => $cell['by'], 'at' => $cell['at'], 'secret' => $cell['secret'], 'unloaded' => true];
                } elseif (in_array($full, ['botcake.flow.shipping.options', 'botcake.field.message.options'], true)) {
                    unset($cell['line'], $cell['tone']); // a copy of the whole list that nothing reads
                }
            }
            unset($cell);
        }
        unset($row);
        $this->assertSame([27, 2], [$left, $kept]);
        $this->assertSame(json_decode(json_encode($want), true), self::firstData($html), 'the same rows, order, cells, columns and everything else');
        $this->assertSame(array_column($old['rows'], 'key'), array_map('strval', array_column(self::firstData($html)['rows'], 'key')));
    }

    public function test_A1_2_no_part_of_a_left_out_value_is_in_the_page(): void
    {
        $this->pages();
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        foreach (['PROMPT START', 'PROMPT END', 'Seq 1 text', 'Seq 2 text', 'AUTO text', 'Only the bot', 'Tres seq', 'Another page, with', '9876', 'the newer active', 'ALL PAGE', 'AD GROUP', 'INACTIVE'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $this->assertStringContainsString('Starts with an invisible character', $html, 'a page that can\'t be asked for keeps its values');
        $this->assertLessThan(strlen($this->oldPage()) - 5 * strlen($this->long), strlen($html));
    }

    // ---- item 2: the request ----

    public function test_A2_1_every_page_gets_exactly_its_left_out_cells_of_the_old_grid(): void
    {
        $this->pages();
        $asked = 0;
        foreach ($this->oldGrid()['rows'] as $row) {
            if (in_array($row['key'], self::KEPT, true)) continue;
            $cells = array_filter($row['cells'], fn ($full) => self::isLeftOut($full), ARRAY_FILTER_USE_KEY);
            foreach ([$row['name'], $row['key'], mb_strtoupper($row['name'], 'UTF-8'), '  ' . str_replace(' ', '   ', $row['name']) . ' '] as $name) {
                $res = $this->values((string) $name)->assertOk();
                $this->assertSame(['page' => (string) $row['key'], 'cells' => $cells], $res->json(), (string) $name);
                $asked++;
            }
            if (!$cells) $this->assertStringContainsString('"cells":{}', $res->getContent(), 'no cells: an empty map, not a list');
        }
        $this->assertGreaterThan(50, $asked);
        $this->assertSame(['chatbot.seq_1', 'chatbot.seq_2', 'chatbot.seq_3', 'chatbot.seq_4'], array_keys($this->values('page tres')->json('cells')), 'every spelling of the page');
        $this->assertSame('the newer active row', $this->values('Page Doble')->json('cells')['chatbot.seq_1']['value']);
    }

    public function test_A2_2_the_values_are_the_current_ones(): void
    {
        $this->pages();
        $this->get(self::PAGE)->assertOk();
        $this->settings()->set('Page Uno', 'chatbot', 'seq_1', 'newer text', false, Auth::id());
        $this->settings()->deactivate($this->settings()->pageQuery('Page Uno')->where('key', 'seq_2')->where('active', true)->first());
        $cells = $this->values('Page Uno')->assertOk()->json('cells');
        $this->assertSame('newer text', $cells['chatbot.seq_1']['value']);
        $this->assertArrayNotHasKey('chatbot.seq_2', $cells);
    }

    public function test_A2_3_a_page_outside_the_grid_gets_a_clear_404_and_a_bad_name_a_422(): void
    {
        $this->pages();
        $this->raw('Page Analyst Lang', 'rts_pct', '5', ['provider' => \App\Services\AnalystRts::PROVIDER]);
        $grid = array_column($this->oldGrid()['rows'], 'key');
        foreach (['Wala nito', '_all', ' _ALL ', 'Page Grupo Lang', 'Page Analyst Lang', 'Page Patay', 'Page', 'Page Un', '%', 'Page%', '_________', 'Page Uno\' OR 1=1 -- '] as $name) {
            $this->assertNotContains($this->settings()->pageKey($name), $grid);
            $this->assertSame(['error' => 'This page isn\'t in the grid. Reload the page.'], $this->values($name)->assertNotFound()->json(), $name);
        }
        foreach (['', '   ', ['Page Uno'], null] as $bad) {
            $this->assertSame(['error' => 'The page is required.'], $this->values($bad)->assertStatus(422)->json());
        }
        $this->getJson(self::URL)->assertStatus(422);
        $this->assertSame([], $this->values('Page Orders Lang')->assertOk()->json('cells'), 'in the grid because of its orders');
    }

    public static function brokenNames(): array
    {
        $out = [];
        foreach (['a lone byte' => "\xFF", 'a cut character' => "\xC3", 'a bad continuation' => "\xE2\x28\xA1", 'a surrogate' => "\xED\xA0\x80"] as $what => $bytes) {
            $out += ["$what at the start" => [$bytes . 'Page Uno'], "$what in the middle" => ['Page' . $bytes . 'Uno'], "$what at the end" => ['Page Uno' . $bytes], "$what alone" => [$bytes]];
        }

        return $out;
    }

    /** A name that isn't valid UTF-8 can't be a page of the grid: it's refused before it's compared with anything. */
    #[DataProvider('brokenNames')]
    public function test_A2_9_a_name_that_is_not_valid_utf_8_gets_a_422(string $name): void
    {
        $this->pages();
        $this->assertFalse(mb_check_encoding($name, 'UTF-8'));
        $res = $this->getJson(self::URL . '?page_name=' . rawurlencode($name));
        $this->assertSame([422, ['error' => 'The page is required.']], [$res->status(), $res->json()]);
    }

    public function test_A2_10_ordinary_and_accented_names_still_work(): void
    {
        $this->pages();
        $this->raw('Tindahan ni Ñoño 😊 店', 'seq_1', 'An emoji and other letters');
        foreach (['Page Uno' => 'page uno', 'PÁGINA Ñ' => 'página ñ', '2026' => '2026', 'TINDAHAN NI ÑOÑO 😊 店' => 'tindahan ni ñoño 😊 店', "page\u{00A0}tres" => 'page tres'] as $name => $key) {
            $res = $this->getJson(self::URL . '?page_name=' . rawurlencode((string) $name))->assertOk();
            $this->assertSame((string) $key, $res->json('page'));
            $this->assertNotSame([], $res->json('cells'));
        }
    }

    public function test_A2_4_secrets_are_never_sent_and_other_input_changes_nothing(): void
    {
        $this->pages();
        $res = $this->values('Page Uno')->assertOk();
        $this->assertSame(['••••9876', true], [$res->json('cells')['chatbot.hidden_code']['value'], $res->json('cells')['chatbot.hidden_code']['secret']]);
        $stored = PageSetting::where('is_secret', true)->pluck('value')->all();
        $this->assertGreaterThan(5, count($stored));
        $html = $this->get(self::PAGE)->getContent();
        foreach (['chatbot-secret', 'custom-secret', 'forbeast-token', 'webhook-secret', self::TOKEN, ...$stored] as $never) {
            $this->assertStringNotContainsString($never, $res->getContent());
            $this->assertStringNotContainsString($never, $html);
        }
        foreach (array_keys($res->json('cells')) as $full) $this->assertStringStartsWith('chatbot.', $full);
        $this->assertSame($res->getContent(), $this->getJson(self::URL . '?page_name=Page+Uno&provider=botcake&key=token&page=Page+Dos&since=1&secret=1')->getContent());
        $this->postJson(self::URL, ['page_name' => 'Page Uno'])->assertStatus(405);
    }

    /** MySQL finds more names than the grid does (capitals, accents, spaces): the answer must still have one page only. */
    public function test_A2_5_rows_of_other_names_that_the_database_finds_are_left_out(): void
    {
        $this->pages();
        $this->assertSame(['Another page, with no accents'], array_column($this->values('Pagina N')->json('cells'), 'value'));
        $this->assertNotContains('Another page, with no accents', array_column($this->values('Página Ñ')->json('cells'), 'value'));
        $this->assertSame(['A longer name'], array_column($this->values('Page Uno 2')->json('cells'), 'value'));
        $this->assertSame(['Wildcards are plain text'], array_column($this->values('50%_off \\ shop')->json('cells'), 'value'));
    }

    public function test_A2_6_few_queries_whatever_the_number_of_pages(): void
    {
        $this->pages();
        $this->values('Page Uno')->assertOk(); // fills the cache of the orders
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->values('Page Uno')->assertOk();
            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'page_settings') || str_contains($q['query'], 'macro_output') || str_contains($q['query'], 'botcake_')));
        };
        $before = $count();
        for ($i = 0; $i < 30; $i++) $this->raw('Extra page ' . $i, 'seq_1', 'x');
        $this->assertSame([2, 2], [$before, $count()], 'the names, then the rows of the page');
    }

    // ---- item 2: access and the limit ----

    public function test_A2_7_the_request_refuses_whoever_the_page_refuses(): void
    {
        $this->pages();
        $names = fn (string $route) => array_values(array_filter(Route::getRoutes()->getByName($route)->gatherMiddleware(), fn ($m) => is_string($m) && !str_starts_with($m, 'throttle:')));
        $this->assertSame($names('page-settings.index'), $names('page-settings.values'));

        Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        $link = DB::table('nav_links')->insertGetId(['key' => 'page_settings', 'label' => 'Page Settings', 'route_url' => self::PAGE, 'is_active' => true, 'sort_order' => 999, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nav_link_role_visibility')->insert([['nav_link_id' => $link, 'role' => 'Marketing', 'is_visible' => true], ['nav_link_id' => $link, 'role' => 'Encoder', 'is_visible' => false]]);
        foreach (['CEO' => 200, 'Marketing' => 200, 'Marketing - OIC' => 404, 'Encoder' => 404, 'Data Encoder' => 404, '' => 404] as $role => $status) {
            $this->actingAs($this->user($role, 'r' . md5($role) . '@example.test'));
            $this->get(self::PAGE)->assertStatus($status);
            $res = $this->values('Page Uno')->assertStatus($status);
            if ($status !== 200) $this->assertStringNotContainsString('PROMPT START', $res->getContent());
            $this->values('Wala nito')->assertNotFound();
        }

        Schema::create('allowed_ips', function (Blueprint $t) { $t->id(); $t->string('ip_address'); $t->timestamps(); });
        $this->withMiddleware(AllowedIpMiddleware::class);
        $this->actingAs($this->user('Marketing', 'ip@example.test')); // with access; the CEO may use any address
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get(self::PAGE)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->values('Page Uno')->assertForbidden();
        Auth::logout();
        $this->values('Page Uno')->assertUnauthorized();
        $this->get(self::URL . '?page_name=Page+Uno')->assertRedirect($this->get(self::PAGE)->headers->get('Location'));
    }

    public function test_A2_8_the_121st_request_in_a_minute_by_one_user_gets_429(): void
    {
        $this->pages();
        for ($i = 0; $i < 130; $i++) $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 10:09:59'))->assertOk();
        for ($i = 1; $i <= 120; $i++) $this->values($i % 2 ? 'Page Walang Bot' : 'Wala nito')->assertStatus($i % 2 ? 200 : 404);
        $this->values('Page Uno')->assertStatus(429);
        $this->get(self::PAGE)->assertOk();
        $this->getJson(self::PAGE . '/customer-counts')->assertOk();
        $this->postJson(self::PAGE . '/cell', ['page_name' => 'Page Uno', 'provider' => 'sms', 'key' => 'sender', 'value' => 'X'])->assertOk();
        $me = Auth::user();
        $this->actingAs($this->user('CEO', 'ceo2@example.test'));
        $this->values('Page Uno')->assertOk(); // another person has their own limit
        $this->actingAs($me);
        $this->travel(61)->seconds();
        $this->values('Page Uno')->assertOk();
    }

    // ---- item 4 and item 6: everything else keeps the full data ----

    public function test_A6_1_build_grid_changes_and_history_are_the_same_as_the_old_code(): void
    {
        $this->pages();
        $grid = app(PageSettingsGrid::class);
        $old = app(OldPageSettingsGrid::class);
        $this->assertSame($this->oldGrid(), $grid->build());
        $this->assertSame($this->oldGrid(), $this->get(self::PAGE)->viewData('grid'), 'the controller gives every page file the full data');
        foreach (['', '?unloaded=1', '?first=1&small=1&values=0&form=small'] as $query) {
            $this->assertSame(json_decode(json_encode($this->oldGrid()), true), $this->getJson(self::PAGE . '/grid' . $query)->assertOk()->json(), $query);
        }
        $since = Carbon::parse('2026-10-20 09:59:00');
        $changes = $grid->changes($since);
        $this->assertSame($old->changes($since), $changes);
        $this->assertContains($this->long . ' of Page Uno', array_column(array_filter(array_column($changes['cells'], 'cell')), 'value'), 'a poll has the whole new value');
        $this->assertSame(json_decode(json_encode($changes), true), $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:59:00') . '&first=1')->json());
        $this->assertSame($old->history('Page Uno', 'chatbot', 'seq_2'), $grid->history('Page Uno', 'chatbot', 'seq_2'));
        $plan = fn () => (fn () => $this->plannedPages())->call(app(BotcakeSyncAll::class));
        $this->assertSame(['Page Dos', 'Page Uno', 'Página Ñ', '2026', 'constructor', 'Page Hindi Pa'], array_values(array_unique($plan()[0])));
    }

    public function test_A6_2_the_old_page_gets_every_value(): void
    {
        $this->pages();
        $first = self::firstData($this->oldPage());
        $this->assertSame(json_decode(json_encode($this->oldGrid()), true), $first);
        foreach ($first['rows'] as $row) foreach ($row['cells'] as $cell) $this->assertIsString($cell['value']);
    }

    /** The new page asks for the smaller data only when the route is loaded; it's never a 500. */
    public function test_A6_3_without_the_route_the_new_page_gets_every_value(): void
    {
        $this->pages();
        $this->assertArrayNotHasKey('value', self::cellOf(self::firstData($this->get(self::PAGE)->getContent())));
        $routes = new RouteCollection;
        foreach (Route::getRoutes()->getRoutes() as $route) if ($route->getName() !== 'page-settings.values') $routes->add($route);
        $this->assertCount(count(Route::getRoutes()->getRoutes()) - 1, $routes->getRoutes());
        Route::setRoutes($routes);

        $this->assertSame(json_decode(json_encode($this->oldGrid()), true), self::firstData($this->get(self::PAGE)->assertOk()->getContent()));
        $this->values('Page Uno')->assertNotFound();
        $this->getJson(self::PAGE . '/grid?since=' . urlencode('2026-10-20 09:59:00'))->assertOk();
        $this->postJson(self::PAGE . '/cell', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'seq_1', 'value' => 'X'])->assertOk()->assertJsonPath('status', 'replaced');
    }

    public static function missingMethods(): array
    {
        $grid = 'app/Services/PageSettingsGrid.php';
        $controller = 'app/Http/Controllers/PageSettingController.php';

        return [
            'nothing is missing' => [[], true], // a check of this test: the same steps give the smaller data
            'the grid has no first()' => [[$grid => ['first']]],
            'the grid has no values()' => [[$grid => ['values']]],
            'the grid has neither' => [[$grid => ['first', 'values']]],
            'the controller has no values()' => [[$controller => ['values']]],
        ];
    }

    /**
     * Old and new files together: the new page with a grid or controller that doesn't have a method yet. Each run has its own
     * process, which loads the real class with only that method renamed. The database is the one of phpunit.xml there too.
     */
    #[DataProvider('missingMethods')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_A6_5_without_a_new_method_the_new_page_gets_every_value(array $missing, bool $small = false): void
    {
        $this->assertSame(['sqlite', ':memory:'], [config('database.default'), config('database.connections.sqlite.database')]);
        $this->pages();
        foreach ($missing as $file => $methods) {
            $class = str_replace(['app/', '/', '.php'], ['App/', '\\', ''], $file);
            $this->assertFalse(class_exists($class, false), $class . ' isn\'t loaded yet');
            $code = preg_replace('/^<\?php/', '', file_get_contents(base_path($file)), 1);
            foreach ($methods as $method) $code = preg_replace('/^    public function ' . $method . '\(/m', '    public function ' . $method . 'IsNotHereYet(', $code, -1, $n) ?? '';
            $this->assertSame(1, $n, 'only that method is renamed');
            eval($code);
            foreach ($methods as $method) $this->assertFalse(method_exists($class, $method));
        }
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $first = self::firstData($html);
        $unloaded = 0;
        foreach ($first['rows'] as $row) foreach ($row['cells'] as $cell) $unloaded += (int) (array_key_exists('unloaded', $cell) || !array_key_exists('value', $cell));
        $this->assertSame(1, preg_match('/^    const VALUES_URL = (.*);$/m', $html, $url));
        $this->assertSame($small ? [27, url(self::URL)] : [0, ''], [$unloaded, json_decode($url[1])]);
        if (!$small) $this->assertSame(json_decode(json_encode($this->oldGrid()), true), $first);
    }

    private static function cellOf(array $first): array
    {
        return collect($first['rows'])->firstWhere('key', 'page uno')['cells']['chatbot.prompt_1'];
    }

    public static function changes(): array
    {
        return ['renamed' => ['Page Bagong Pangalan'], 'removed' => [null]];
    }

    #[DataProvider('changes')]
    public function test_A7_1_a_page_that_was_renamed_or_removed_gets_the_404(?string $name): void
    {
        $this->pages();
        $this->values('Page Bot Lang')->assertOk();
        $rows = DB::table('page_settings')->where('page_name', 'Page Bot Lang');
        $name === null ? $rows->delete() : $rows->update(['page_name' => $name]);
        $this->values('Page Bot Lang')->assertNotFound()->assertJsonPath('error', 'This page isn\'t in the grid. Reload the page.');
        if ($name !== null) $this->assertSame('Only the bot', $this->values($name)->assertOk()->json('cells')['chatbot.seq_1']['value']);
    }
}
