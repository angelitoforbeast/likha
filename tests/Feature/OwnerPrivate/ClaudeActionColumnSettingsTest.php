<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\OwnerColumnSettingsController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class ClaudeActionColumnSettingsTest extends OwnerPrivateTestCase
{
    /** Ang apat na CEO-only note column, sa ayos nila: kasunod agad ng 'action'. */
    private const NOTES = ['claude_action', 'claude_reason', 'ceo_action', 'ceo_reason'];

    private function save(string $key, array $config): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($config), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> table, role, saved settings key */
    public static function tablesAndRoles(): array
    {
        return [
            'owner_private / Marketing'      => ['owner_private', 'Marketing Staff 1', 'owner_private_cols'],
            'breakdown / Marketing - OIC'    => ['breakdown', 'Marketing - OIC', 'breakdown_cols'],
        ];
    }

    #[DataProvider('tablesAndRoles')]
    public function test_non_ceo_always_hides_the_note_columns(string $table, string $role, string $key): void
    {
        $ctl = new OwnerColumnSettingsController();

        // walang saved config (breakdown = all visible by default)
        $this->assertEqualsCanonicalizing(self::NOTES, array_intersect(self::NOTES, $ctl->loadConfig($table, $role)['hidden']));

        // kahit ibigay ng saved visible_by_role
        $this->save($key, ['visible_by_role' => [$role => array_merge(['action'], self::NOTES)]]);
        $hidden = $ctl->loadConfig($table, $role)['hidden'];
        foreach (self::NOTES as $id) {
            $this->assertContains($id, $hidden);
        }
        $this->assertNotContains('action', $hidden);
    }

    #[DataProvider('tablesAndRoles')]
    public function test_ceo_sees_the_note_columns_by_default_right_after_action(string $table): void
    {
        $config = (new OwnerColumnSettingsController())->loadConfig($table, 'CEO');

        foreach (self::NOTES as $id) {
            $this->assertNotContains($id, $config['hidden']);
        }
        $i = array_search('action', $config['order'], true);
        $this->assertSame(self::NOTES, array_slice($config['order'], $i + 1, 4));
    }

    /** @return array<string, array{0: array, 1: array}> saved order, order na inaasahan sa simula */
    public static function olderOrders(): array
    {
        return [
            'knows neither note type'   => [['hold', 'action', 'adspent', 'orders'], ['hold', 'action', 'claude_action', 'claude_reason', 'ceo_action', 'ceo_reason', 'adspent', 'orders']],
            'knows only the claude ids' => [['hold', 'action', 'claude_action', 'claude_reason', 'adspent', 'orders'], ['hold', 'action', 'claude_action', 'claude_reason', 'ceo_action', 'ceo_reason', 'adspent', 'orders']],
        ];
    }

    #[DataProvider('olderOrders')]
    public function test_an_older_saved_order_gets_the_note_columns_right_after_action(array $saved, array $expected): void
    {
        $ctl = new OwnerColumnSettingsController();

        foreach (['owner_private' => 'owner_private_cols', 'breakdown' => 'breakdown_cols'] as $table => $key) {
            $this->save($key, ['order' => $saved]);
            // Spec 386: the Page Summary's Adspent (1D) also goes right after Adspent in an older order.
            $want = $expected;
            if ($table === 'owner_private') array_splice($want, array_search('adspent', $want, true) + 1, 0, ['adspent_1d']);
            foreach ([$ctl->loadConfig($table, 'CEO')['order'], $ctl->loadConfigMatrix($table)['order']] as $order) {
                $this->assertSame($want, array_slice($order, 0, count($want)), $table);
            }
        }
    }

    // ── Part A: mga column na ito ay gumagana gaya ng kahit anong column (kapareho ng 'action') ──

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Kailangan ng layout at ng /owner/private + breakdown pages (gaya ng ClaudeActionViewTest).
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
        });
        Schema::create('fee_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->decimal('setting_value', 14, 6)->nullable();
            $t->date('effective_date')->nullable();
            $t->string('description')->nullable();
            $t->string('host_scope')->nullable();
            $t->timestamps();
        });
        $this->actingAs($this->user('CEO'));
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> table, saved settings key */
    public static function sections(): array
    {
        return [
            'owner_private' => ['owner_private', 'owner_private_cols'],
            'breakdown'     => ['breakdown', 'breakdown_cols'],
        ];
    }

    private function catalogOrder(string $table): array
    {
        return array_column(OwnerColumnSettingsController::CATALOG[$table], 'id');
    }

    private function postSave(string $table, array $fields)
    {
        return $this->postJson(route('owner.column-settings.save'), ['table' => $table] + $fields)->assertOk();
    }

    private function settingsUrl(string $table): string
    {
        return '/owner/column-settings/' . str_replace('_', '-', $table);
    }

    /** Ang hidden list na ipinadala ng totoong page + ang HTML (breakdown: para sa mga <th>). */
    private function pageState(string $table): array
    {
        if ($table === 'owner_private') {
            $html = $this->get('/owner/private')->assertOk()->getContent();
            $this->assertSame(1, preg_match('/window\.__OWNER_PRIVATE_COLS__ = (\{.*\});/', $html, $m));
            $cfg = json_decode($m[1], true);
            $this->assertIsArray($cfg);

            return [$cfg['hidden'], $html];
        }
        $html = $this->get('/owner/private/breakdown?page_key=page+a&start_date=2026-10-01&end_date=2026-10-03')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/\bhidden:\s+(\[[^\]]*\]),/', $html, $m));

        return [json_decode($m[1], true), $html];
    }

    #[DataProvider('sections')]
    public function test_ceo_hide_and_show_of_the_note_columns_works_like_action(string $table): void
    {
        $ctl = new OwnerColumnSettingsController();
        $three = array_merge(['action'], self::NOTES);

        $this->postSave($table, ['order' => $this->catalogOrder($table), 'hidden' => $three]);
        [$pageHidden, $html] = $this->pageState($table);
        foreach ($three as $id) {
            $this->assertContains($id, $ctl->loadConfig($table, 'CEO')['hidden'], $id);
            $this->assertContains($id, $pageHidden, $id);
        }
        if ($table === 'breakdown') {
            $this->assertStringNotContainsString('Claude Action</th>', $html);
            $this->assertStringNotContainsString('Claude Reason</th>', $html);
        }

        $this->postSave($table, ['order' => $this->catalogOrder($table), 'hidden' => []]);
        [$pageHidden, $html] = $this->pageState($table);
        foreach ($three as $id) {
            $this->assertNotContains($id, $ctl->loadConfig($table, 'CEO')['hidden'], $id);
            $this->assertNotContains($id, $pageHidden, $id);
        }
        if ($table === 'breakdown') {
            $this->assertStringContainsString('Claude Action</th>', $html);
            $this->assertStringContainsString('Claude Reason</th>', $html);
        }
    }

    /** Ang apat na id ay kasunod agad ng 'action' sa order. */
    private function assertClaudeAfterAction(array $order, string $msg): void
    {
        $i = array_search('action', $order, true);
        $this->assertNotFalse($i, $msg);
        $this->assertSame(self::NOTES, array_slice($order, $i + 1, 4), $msg);
    }

    private function assertCeoSeesClaudeAfterAction(string $table): void
    {
        $ctl = new OwnerColumnSettingsController();
        $config = $ctl->loadConfig($table, 'CEO');
        $this->assertClaudeAfterAction($config['order'], 'loadConfig');
        $this->assertClaudeAfterAction($ctl->loadConfigMatrix($table)['order'], 'matrix');
        foreach (self::NOTES as $id) {
            $this->assertNotContains($id, $config['hidden'], $id);
        }
    }

    private function resetFrom(string $table)
    {
        return $this->from($this->settingsUrl($table))
            ->post(route('owner.column-settings.reset-to-default', $table))
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function raw(string $key): ?string
    {
        return DB::table('app_settings')->where('key', $key)->value('value');
    }

    #[DataProvider('sections')]
    public function test_save_as_default_then_reset_restores_the_snapshot_with_the_claude_columns(string $table, string $key): void
    {
        $this->postSave($table, ['order' => $this->catalogOrder($table), 'hidden' => ['hold']]);
        $this->from($this->settingsUrl($table))
            ->post(route('owner.column-settings.save-as-default', $table))
            ->assertRedirect()->assertSessionHasNoErrors();
        $snapshot = $this->raw($key);

        $this->postSave($table, ['hidden' => array_merge(['hold'], self::NOTES)]);
        $this->assertNotSame($snapshot, $this->raw($key));

        $this->resetFrom($table);
        $this->assertSame($snapshot, $this->raw($key));
        $this->assertCeoSeesClaudeAfterAction($table);
    }

    #[DataProvider('sections')]
    public function test_reset_to_an_older_snapshot_without_the_claude_ids_still_places_them_after_action(string $table, string $key): void
    {
        $this->save($key . '_default', [
            'order'           => ['hold', 'action', 'adspent', 'orders'],
            'hidden'          => ['hold'],
            'visible_by_role' => ['Marketing Staff 1' => ['hold', 'action']],
        ]);

        $this->resetFrom($table);

        $this->assertCeoSeesClaudeAfterAction($table);
    }

    #[DataProvider('sections')]
    public function test_reset_without_a_snapshot_uses_the_code_default_with_the_claude_columns(string $table, string $key): void
    {
        $this->postSave($table, ['hidden' => self::NOTES]);
        $this->assertNull($this->raw($key . '_default'));

        $this->resetFrom($table);

        $this->assertCeoSeesClaudeAfterAction($table);
    }

    #[DataProvider('sections')]
    public function test_settings_page_sends_a_row_and_label_for_each_claude_column(string $table): void
    {
        $html = $this->get($this->settingsUrl($table))->assertOk()->getContent();

        // @js = JSON.parse('<js-escaped json>'): i-decode ang string literal, saka ang JSON.
        $this->assertSame(1, preg_match("/sectionState\\('{$table}', JSON\\.parse\\('(.*?)'\\), /", $html, $m));
        $matrix = json_decode((string) json_decode('"' . $m[1] . '"'), true);
        $this->assertIsArray($matrix);
        $this->assertClaudeAfterAction($matrix['order'], 'matrix sent to the page');

        $this->assertSame(1, preg_match('/const COL_CATALOG\s*=\s*(\{.*\});/', $html, $c));
        $labels = array_column(json_decode($c[1], true)[$table], 'label', 'id');
        // Spec 339: the Page Summary section has no "(CEO)" on this one column; Breakdown keeps it.
        $this->assertSame($table === 'owner_private' ? 'Claude Action' : 'Claude Action (CEO)', $labels['claude_action']);
        $this->assertSame('Claude Reason (CEO)', $labels['claude_reason']);
        $this->assertSame('CEO Action', $labels['ceo_action']);
        $this->assertSame('CEO Reason', $labels['ceo_reason']);
    }

    // Client-rendered ang mga row, kaya ang tsine-check dito ay ang ipinapadala ng server:
    // ang CEO-only list, ang disabled binding ng team checkbox, at ang guards sa sectionState.
    #[DataProvider('sections')]
    public function test_settings_page_locks_the_claude_columns_for_the_team_checkboxes(string $table): void
    {
        $html = $this->get($this->settingsUrl($table))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/const COL_CEO_ONLY\s*=\s*(\[[^\]]*\]);/', $html, $m), 'missing: COL_CEO_ONLY constant');
        // Spec 339: the CEO can tick claude_action per role, on the Page Summary section only.
        $this->assertSame($table === 'owner_private' ? ['claude_reason', 'ceo_action', 'ceo_reason'] : self::NOTES, json_decode($m[1], true));

        $has = fn (string $needle) => str_contains($html, $needle);
        $this->assertTrue($has(':disabled="isCeoOnly(id)"'), 'missing: :disabled="isCeoOnly(id)" on the role checkbox');
        $this->assertTrue($has(":title=\"isCeoOnly(id) ? 'CEO only' : null\""), 'missing: CEO only title binding');

        // Ang CEO checkbox ay walang :disabled.
        $this->assertSame(1, preg_match('/<span class="role-cell ceo".*?<\/span>/s', $html, $ceo), 'missing: CEO checkbox cell');
        $this->assertStringNotContainsString(':disabled', $ceo[0]);

        // Sa sectionState lang tumingin (may ibang async save() sa naunang function).
        $state = substr($html, (int) strpos($html, 'function sectionState('));
        foreach (['isVisibleForRole(id, role)', 'toggleRoleVisible(id, role, visible)', 'async save()'] as $fn) {
            $this->assertSame(1, preg_match('/' . preg_quote($fn, '/') . ' \{(.*?)\n        \},/s', $state, $body), "missing: {$fn} in sectionState");
            $this->assertTrue(str_contains($body[1], 'isCeoOnly('), "missing: isCeoOnly( guard in {$fn}");
        }
    }

    // ── Part B: walang paraan para maging visible ang claude_* sa non-CEO ──

    private const TEAM = ['Marketing - OIC', 'Marketing Staff 1'];

    /** @param list<string> $ticked the note columns the settings page shows as ticked for the team (spec 339) */
    private function assertClaudeLockedForTeam(string $table, string $msg, array $ticked = []): void
    {
        $ctl = new OwnerColumnSettingsController();
        $matrix = $ctl->loadConfigMatrix($table);
        foreach (self::TEAM as $role) {
            $this->assertSame($ticked, array_values(array_intersect(self::NOTES, $matrix['visible_by_role'][$role])), "{$msg}: matrix {$role}");
            $hidden = $ctl->loadConfig($table, $role)['hidden'];
            foreach (self::NOTES as $id) {
                $this->assertContains($id, $hidden, "{$msg}: {$role} {$id}");
            }
        }
    }

    #[DataProvider('sections')]
    public function test_a_posted_team_tick_on_the_claude_columns_is_not_stored(string $table, string $key): void
    {
        $this->assertClaudeLockedForTeam($table, 'no saved row'); // breakdown "all ids by default" case too

        $grant = array_merge(['action'], self::NOTES);
        $response = $this->postSave($table, ['visible_by_role' => ['Marketing - OIC' => $grant, 'Marketing Staff 1' => $grant]]);

        // Spec 339: on the Page Summary table the CEO's tick of claude_action, and only it, is saved.
        $tick = $table === 'owner_private' ? ['claude_action:ticked'] : [];
        $stored = json_decode($this->raw($key), true)['visible_by_role'];
        foreach (self::TEAM as $role) {
            $this->assertSame(array_merge(['action'], $tick), $stored[$role], "stored {$role}");
            $this->assertSame(array_merge(['action'], $tick), $response->json("config.visible_by_role.{$role}"), "response {$role}");
            $this->assertNotContains('action', (new OwnerColumnSettingsController())->loadConfig($table, $role)['hidden']);
        }
        $this->assertClaudeLockedForTeam($table, 'after save', $tick ? ['claude_action'] : []);
    }

    #[DataProvider('sections')]
    public function test_a_stored_team_grant_on_the_claude_columns_stays_hidden_through_save_as_default_and_reset(string $table, string $key): void
    {
        $grant = array_merge(['action'], self::NOTES);
        $row = ['order' => $this->catalogOrder($table), 'hidden' => [], 'visible_by_role' => ['Marketing - OIC' => $grant, 'Marketing Staff 1' => $grant]];

        $this->save($key, $row);
        $this->assertClaudeLockedForTeam($table, 'older live row');

        $this->from($this->settingsUrl($table))
            ->post(route('owner.column-settings.save-as-default', $table))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertClaudeLockedForTeam($table, 'after save-as-default');

        $this->save($key, ['order' => $this->catalogOrder($table)]);
        $this->save($key . '_default', $row);
        $this->resetFrom($table);
        $this->assertClaudeLockedForTeam($table, 'after reset');
    }

    /** Ang dalawang save route lang ang write route na may 'claude' o 'ceo-action'; POST lang, nasa web (CSRF) + auth. Ang refusal per role: ClaudeActionSaveRouteTest. */
    public function test_the_only_claude_and_ceo_action_write_routes_are_the_two_ceo_save_routes(): void
    {
        $writes = [];
        foreach (Route::getRoutes() as $route) {
            $isWrite = array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            $text = strtolower((string) $route->getName() . ' ' . $route->uri());
            if ($isWrite && (str_contains($text, 'claude') || str_contains($text, 'ceo-action'))) {
                $writes[$route->getName()] = $route;
            }
        }

        $this->assertEqualsCanonicalizing(['owner.private.claude-action.save', 'owner.private.ceo-action.save'], array_keys($writes));
        foreach ($writes as $route) {
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['OPTIONS'])));
            $this->assertEqualsCanonicalizing(['web', 'auth'], array_values(array_intersect($route->gatherMiddleware(), ['web', 'auth'])));
        }
    }
}
