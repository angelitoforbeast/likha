<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\OwnerColumnSettingsController;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 339, S-339.1: the CEO ticks Claude Action per role on the Page Summary settings page. A tick is saved as
 * "claude_action:ticked" in the role's visible_by_role list; a plain "claude_action" (what older code and older data
 * could hold) is never a tick.
 */
class ClaudeActionRolesSettingsTest extends OwnerPrivateTestCase
{
    use RunsColumnSettingsScript;

    private const KEY    = 'owner_private_cols';
    private const TICK   = 'claude_action:ticked';
    private const OIC    = 'Marketing - OIC';
    private const TEAM   = [self::OIC, 'Marketing Staff 1'];
    private const OTHERS = ['claude_reason', 'ceo_action', 'ceo_reason'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->actingAs($this->user('CEO'));
    }

    private function ctl(): OwnerColumnSettingsController
    {
        return new OwnerColumnSettingsController();
    }

    private function store(mixed $config, string $key = self::KEY): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => $key], [
            'value' => is_string($config) ? $config : json_encode($config), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function stored(string $key = self::KEY): array
    {
        return json_decode((string) DB::table('app_settings')->where('key', $key)->value('value'), true) ?? [];
    }

    private function saveCols(array $fields, string $table = 'owner_private')
    {
        return $this->postJson(route('owner.column-settings.save'), ['table' => $table] + $fields);
    }

    private function tick(string ...$roles): void
    {
        $lists = [];
        foreach (self::TEAM as $r) $lists[$r] = in_array($r, $roles, true) ? ['action', 'claude_action'] : ['action'];
        $this->saveCols(['visible_by_role' => $lists])->assertOk();
    }

    /** @return list<string> the team roles the server check lets through */
    private function ticked(): array
    {
        return array_values(array_filter(self::TEAM, fn ($r) => $this->ctl()->roleSeesClaudeAction($r)));
    }

    private function button(string $name, string $table = 'owner_private'): void
    {
        $this->from('/owner/column-settings')->press(route("owner.column-settings.{$name}", $table));
    }

    private function press(string $url): void
    {
        $this->post($url)->assertRedirect()->assertSessionHasNoErrors();
    }

    /** Everything that decides what a page lists: no place may hold the saved value of a tick as a column. */
    private function assertTickIsNoColumn(string $msg): void
    {
        foreach (array_keys(OwnerColumnSettingsController::CATALOG) as $table) {
            $seen = ['matrix' => $this->ctl()->loadConfigMatrix($table)];
            foreach ([null, 'CEO', ...self::TEAM, 'Encoder'] as $role) $seen[$role ?? 'null'] = $this->ctl()->loadConfig($table, $role);
            $this->assertStringNotContainsString(':ticked', json_encode($seen), "{$msg}: {$table}");
            foreach ($seen as $who => $cfg) {
                $this->assertSame(count($cfg['order']), count(array_unique($cfg['order'])), "{$msg}: {$table} {$who} order has a duplicate");
                $this->assertEqualsCanonicalizing(array_column(OwnerColumnSettingsController::CATALOG[$table], 'id'), $cfg['order'], "{$msg}: {$table} {$who} order");
            }
        }
    }

    // ── Choose, save, reload ─────────────────────────────────────────────

    /** @return array<string, array{0: list<string>}> */
    public static function choices(): array
    {
        return ['neither' => [[]], 'Marketing only' => [['Marketing Staff 1']], 'OIC only' => [[self::OIC]], 'both' => [self::TEAM]];
    }

    #[DataProvider('choices')]
    public function test_S_339_1_1_each_role_is_ticked_on_its_own_and_reloads(array $roles): void
    {
        $this->assertSame([], $this->ticked(), 'nothing saved');
        $this->tick(...$roles);

        $this->assertSame($roles, $this->ticked());
        $matrix = $this->ctl()->loadConfigMatrix('owner_private')['visible_by_role'];
        foreach (self::TEAM as $r) {
            $on = in_array($r, $roles, true);
            $this->assertSame($on ? ['action', 'claude_action'] : ['action'], $matrix[$r], "reload {$r}");
            $this->assertSame($on ? ['action', self::TICK] : ['action'], $this->stored()['visible_by_role'][$r], "stored {$r}");
        }
        $this->assertTickIsNoColumn('after a save');

        // The same list saved again (what the page sends after a reload) keeps it; an untick ends it at once.
        $this->saveCols(['visible_by_role' => $matrix])->assertOk();
        $this->assertSame($roles, $this->ticked(), 'saved again');
        $this->tick();
        $this->assertSame([], $this->ticked(), 'unticked');
    }

    /** The page state the settings page starts from, and the columns whose team checkboxes it locks. */
    private function settingsPage(string $section): array
    {
        $html = $this->get("/owner/column-settings/{$section}")->assertOk()->getContent();
        $this->assertSame(1, preg_match("/sectionState\\('[a-z_]+', JSON\\.parse\\('(.*?)'\\), /", $html, $m));
        $this->assertSame(1, preg_match('/const COL_CEO_ONLY\s*=\s*(\[[^\]]*\]);/', $html, $l));
        $this->assertSame(1, preg_match('/const COL_CATALOG\s*=\s*(\{.*\});/', $html, $c));

        return [json_decode((string) json_decode('"' . $m[1] . '"'), true), json_decode($l[1], true), json_decode($c[1], true), $html];
    }

    public function test_S_339_1_2_the_page_unlocks_and_renames_only_claude_action_on_the_page_summary_section(): void
    {
        $this->tick('Marketing Staff 1');

        [$matrix, $locked, $catalog, $html] = $this->settingsPage('owner-private');
        $this->assertSame(self::OTHERS, $locked);
        $this->assertSame(['action', 'claude_action'], $matrix['visible_by_role']['Marketing Staff 1']);
        $this->assertSame(['action'], $matrix['visible_by_role'][self::OIC]);
        $labels = array_column($catalog['owner_private'], 'label', 'id');
        $this->assertSame(['Claude Action', 'Claude Reason (CEO)', 'CEO Action', 'CEO Reason'],
            array_map(fn ($id) => $labels[$id], ['claude_action', ...self::OTHERS]));
        $this->assertStringNotContainsString(':ticked', $html);

        // Breakdown: the label, the lock and the (never ticked) checkbox stay as they were.
        [$matrix, $locked, $catalog, $html] = $this->settingsPage('breakdown');
        $this->assertSame(['claude_action', ...self::OTHERS], $locked);
        $this->assertSame('Claude Action (CEO)', array_column($catalog['breakdown'], 'label', 'id')['claude_action']);
        foreach (self::TEAM as $r) $this->assertNotContains('claude_action', $matrix['visible_by_role'][$r], $r);
        $this->assertStringNotContainsString(':ticked', $html);
        foreach (['campaigns', 'daily-summary'] as $section) {
            $this->assertStringNotContainsString(':ticked', $this->settingsPage($section)[3], $section);
        }
    }

    // ── Off by default, whatever was saved before ────────────────────────

    /** @return array<string, array{0: mixed}> */
    public static function oldData(): array
    {
        $all = ['action', 'claude_action', 'claude_reason', 'ceo_action', 'ceo_reason'];

        return [
            'before the lock: every note column'  => [['order' => $all, 'hidden' => [], 'visible_by_role' => ['Marketing Staff 1' => $all, self::OIC => $all]]],
            'lists only, no order'                => [['visible_by_role' => ['Marketing Staff 1' => ['claude_action'], self::OIC => ['claude_action']]]],
            'a tick outside the role lists'       => [['order' => ['action', self::TICK], 'hidden' => [self::TICK], 'claude_action' => self::TEAM, 'visible_by_role' => []]],
            'a tick for another role'             => [['visible_by_role' => ['CEO' => [self::TICK], 'Encoder' => [self::TICK], 'marketing' => [self::TICK]]]],
            'a list that is a string'             => [['visible_by_role' => ['Marketing Staff 1' => self::TICK, self::OIC => 'claude_action']]],
            'nested, as a key, or another case'   => [['visible_by_role' => ['Marketing Staff 1' => [[self::TICK], strtoupper(self::TICK), self::TICK . ' ', true, 0], self::OIC => [self::TICK => true]]]],
            'a keyed list (amendment 2)'          => [['visible_by_role' => ['Marketing Staff 1' => ['x' => self::TICK], self::OIC => [1 => self::TICK, 0 => 'action']]]],
            'visible_by_role that is a string'    => [['visible_by_role' => self::TICK]],
            'a JSON string, a number, broken'     => ['"' . self::TICK . '"'],
            'broken JSON'                         => ['{"visible_by_role":{"Marketing Staff 1":["' . self::TICK . '"]'],
            'empty'                               => [''],
        ];
    }

    #[DataProvider('oldData')]
    public function test_S_339_1_3_no_old_or_odd_saved_data_is_a_tick(mixed $config): void
    {
        $this->store($config);
        $this->assertSame([], $this->ticked(), 'live row');

        // Through Reset (an old default) as well, and through Save as default.
        $this->store(['order' => ['action']]);
        $this->store($config, self::KEY . '_default');
        $this->button('reset-to-default');
        $this->assertSame([], $this->ticked(), 'after Reset');
        $this->button('save-as-default');
        $this->button('reset-to-default');
        $this->assertSame([], $this->ticked(), 'after Save as default and Reset');
    }

    public function test_S_339_1_4_an_old_list_is_not_turned_into_a_tick_by_the_next_save(): void
    {
        $this->store(['order' => ['action', 'claude_action'], 'visible_by_role' => ['Marketing Staff 1' => ['action', 'claude_action'], self::OIC => ['claude_action']]]);

        $this->saveCols(['order' => ['orders', 'action', 'claude_action']])->assertOk();   // a column dragged on /owner/private
        $this->assertSame([], $this->ticked(), 'order only');
        $this->saveCols(['hidden' => ['ship']])->assertOk();
        $this->assertSame([], $this->ticked(), 'hidden only');

        // The page shows the old list unticked, so a full save sends it without claude_action.
        $this->store(['visible_by_role' => ['Marketing Staff 1' => ['action', 'claude_action']]]);
        $this->saveCols($this->ctl()->loadConfigMatrix('owner_private'))->assertOk();
        $this->assertSame([], $this->ticked(), 'full save');
    }

    public function test_S_339_1_5_the_seeded_settings_of_a_new_site_tick_nobody(): void
    {
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_05_19_140000_seed_column_settings_defaults.php', '--force' => true]);
        $this->assertNotSame([], $this->stored());
        $this->assertSame([], $this->ticked());
        $this->button('reset-to-default');
        $this->assertSame([], $this->ticked());
    }

    // ── Only a CEO, only this table and these roles; the browser never decides ──

    public function test_S_339_1_6_a_posted_tick_value_is_ignored_also_from_a_ceo(): void
    {
        $res = $this->saveCols([
            'order' => ['action', self::TICK, 'claude_action'], 'hidden' => [self::TICK, 'ship'],
            'visible_by_role' => ['Marketing Staff 1' => ['action', self::TICK, ' ' . self::TICK], self::OIC => [self::TICK]],
        ])->assertOk();

        $this->assertStringNotContainsString(':ticked', json_encode($this->stored()) . $res->getContent());
        $this->assertSame([], $this->ticked());
        $this->assertTickIsNoColumn('a posted value');
    }

    #[DataProvider('otherTables')]
    public function test_S_339_1_7_no_other_table_stores_or_counts_a_tick(string $table, string $key): void
    {
        $grant = ['claude_action', self::TICK];
        $this->saveCols(['visible_by_role' => ['Marketing Staff 1' => $grant, self::OIC => $grant]], $table)->assertOk();
        $this->assertStringNotContainsString('claude_action', json_encode($this->stored($key)['visible_by_role']));

        $this->store(['visible_by_role' => ['Marketing Staff 1' => $grant, self::OIC => $grant]], $key);
        $this->assertSame([], $this->ticked());
        $this->assertTickIsNoColumn("raw value in {$key}");
        foreach (self::TEAM as $r) {
            $this->assertSame([], $this->ctl()->loadConfigMatrix($table)['visible_by_role'][$r], "{$table} {$r}: the settings page shows no tick");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherTables(): array
    {
        return ['breakdown' => ['breakdown', 'breakdown_cols'], 'campaigns' => ['campaigns', 'campaigns_cols'], 'daily_summary' => ['daily_summary', 'daily_summary_cols']];
    }

    public function test_S_339_1_8_made_up_roles_columns_and_tables(): void
    {
        $this->saveCols(['visible_by_role' => [
            'Encoder' => ['claude_action'], 'CEO' => ['claude_action'], 'marketing' => ['claude_action'],
            'Marketing Staff 1' => ['claude_action ', 'claude_action', 'no_such_column', ['claude_action']], self::OIC => 'claude_action',
        ]])->assertOk();

        $this->assertSame([self::OIC => [], 'Marketing Staff 1' => [self::TICK]], array_intersect_key($this->stored()['visible_by_role'], array_flip(self::TEAM)));
        $this->assertEqualsCanonicalizing(self::TEAM, array_keys($this->stored()['visible_by_role']));
        $this->assertSame(['Marketing Staff 1'], $this->ticked());
        foreach (['Encoder', 'marketing', 'Marketing OIC', 'Marketing – OIC', '', ' Marketing', 'Marketing Head', 'ceo'] as $role) {
            $this->assertFalse($this->ctl()->roleSeesClaudeAction($role), "role '{$role}'");
        }
        $this->assertTrue($this->ctl()->roleSeesClaudeAction('CEO'));

        $before = $this->stored();
        $this->saveCols(['visible_by_role' => ['Marketing Staff 1' => ['claude_action']]], 'no_such_table')->assertStatus(422);
        $this->assertSame($before, $this->stored());
    }

    public function test_S_339_1_9_the_other_three_note_columns_are_never_stored(): void
    {
        $grant = ['action', 'claude_action', ...self::OTHERS, 'claude_reason:ticked', 'ceo_action:ticked', 'ceo_reason:ticked'];
        $this->saveCols(['visible_by_role' => ['Marketing Staff 1' => $grant, self::OIC => $grant]])->assertOk();

        foreach (self::TEAM as $r) {
            $this->assertSame(['action', self::TICK], $this->stored()['visible_by_role'][$r]);
            $this->assertSame(['action', 'claude_action'], $this->ctl()->loadConfigMatrix('owner_private')['visible_by_role'][$r]);
        }

        // Made-up stored ticks of the other three do nothing.
        $this->store(['visible_by_role' => ['Marketing Staff 1' => ['claude_reason:ticked', 'ceo_action:ticked', 'ceo_reason:ticked']]]);
        $this->assertSame([], $this->ctl()->loadConfigMatrix('owner_private')['visible_by_role']['Marketing Staff 1']);
        $this->assertSame([], $this->ticked());
        $this->assertTickIsNoColumn('made-up stored ticks');
    }

    public function test_S_339_1_10_only_a_ceo_can_save_default_or_reset(): void
    {
        $this->tick('Marketing Staff 1');
        $this->store(['visible_by_role' => []], self::KEY . '_default');
        $before = DB::table('app_settings')->orderBy('key')->pluck('value', 'key')->all();

        foreach (['Marketing Staff 1', self::OIC, 'Encoder', ''] as $i => $role) {
            auth()->forgetGuards();
            $this->actingAs($this->user($role, "other{$i}@example.test"));
            foreach (['claude_action', self::TICK] as $id) {
                $this->saveCols(['visible_by_role' => ['Marketing Staff 1' => [$id], self::OIC => [$id]]])->assertNotFound();
            }
            foreach (['save-as-default', 'reset-to-default'] as $name) {
                $this->post(route("owner.column-settings.{$name}", 'owner_private'))->assertNotFound();
            }
            $this->get('/owner/column-settings/owner-private')->assertNotFound();
        }
        auth()->forgetGuards();
        auth()->logout();
        $this->saveCols(['visible_by_role' => ['Marketing Staff 1' => ['claude_action']]])->assertUnauthorized();

        $this->assertSame($before, DB::table('app_settings')->orderBy('key')->pluck('value', 'key')->all());
    }

    // ── Partial saves, defaults, two CEOs ────────────────────────────────

    public function test_S_339_1_11_order_only_and_hidden_only_saves_keep_the_tick_once(): void
    {
        $this->tick('Marketing Staff 1');
        for ($i = 0; $i < 2; $i++) {
            $this->saveCols(['order' => ['orders', 'claude_action', 'action']])->assertOk();
            $this->saveCols(['hidden' => ['claude_action']])->assertOk();   // the CEO's own hidden list is another setting
        }

        $this->assertSame(['action', self::TICK], $this->stored()['visible_by_role']['Marketing Staff 1']);
        $this->assertSame(['Marketing Staff 1'], $this->ticked());
        $this->assertTickIsNoColumn('after partial saves');

        // Only one role sent: the other role's list is empty, as for every column.
        $this->saveCols(['visible_by_role' => [self::OIC => ['claude_action']]])->assertOk();
        $this->assertSame([self::OIC], $this->ticked());
    }

    public function test_S_339_1_12_save_as_default_and_reset_handle_the_tick_like_other_columns(): void
    {
        $this->tick('Marketing Staff 1');
        $this->button('save-as-default');
        $this->tick();
        $this->assertSame([], $this->ticked());
        $this->button('reset-to-default');
        $this->assertSame(['Marketing Staff 1'], $this->ticked(), 'the default a CEO saved with the tick');
        $this->assertTickIsNoColumn('after Reset');

        // A default saved without the tick takes it away; without any default, Reset gives nobody anything.
        $this->tick();
        $this->button('save-as-default');
        $this->tick(...self::TEAM);
        $this->button('reset-to-default');
        $this->assertSame([], $this->ticked(), 'a default without the tick');
        DB::table('app_settings')->where('key', self::KEY . '_default')->delete();
        $this->tick(...self::TEAM);
        $this->button('reset-to-default');
        $this->assertSame([], $this->ticked(), 'no default');
    }

    public function test_S_339_1_13_with_two_ceos_the_last_full_save_wins_as_for_every_column(): void
    {
        $this->tick('Marketing Staff 1');
        $otherTab = $this->ctl()->loadConfigMatrix('owner_private');   // a second CEO's open settings page
        $this->tick();
        $this->assertSame([], $this->ticked());

        $this->saveCols($otherTab)->assertOk();
        $this->assertSame(['Marketing Staff 1'], $this->ticked());
        $this->assertSame(['action'], $this->ctl()->loadConfigMatrix('owner_private')['visible_by_role'][self::OIC]);
    }

    // ── The saved value is nowhere a column id ───────────────────────────

    public function test_S_339_1_14_the_tick_value_is_no_column_in_any_list_order_or_rule(): void
    {
        $this->tick(...self::TEAM);
        // Also where no save puts it: the order and hidden lists of every table, next to ids that get special placement.
        foreach (['owner_private_cols', 'breakdown_cols', 'campaigns_cols', 'daily_summary_cols'] as $key) {
            $this->store([
                'order' => ['ad_delivered', 'action', self::TICK, 'link_clicks', 'date'], 'hidden' => [self::TICK, 'ad_rdt'],
                'visible_by_role' => ['Marketing Staff 1' => [self::TICK, 'action'], self::OIC => [self::TICK, self::TICK]],
            ], $key);
        }
        $this->assertTickIsNoColumn('in every list');
        foreach (self::TEAM as $r) {
            foreach (['claude_action', ...self::OTHERS] as $id) {
                foreach (['owner_private', 'breakdown'] as $table) {
                    $this->assertContains($id, $this->ctl()->loadConfig($table, $r)['hidden'], "{$r} {$table} {$id}: loadConfig() always hides it");
                }
            }
        }
        $this->assertSame(['claude_action'], $this->ctl()->loadConfigMatrix('owner_private')['visible_by_role'][self::OIC], 'a tick stored twice counts once');

        foreach (OwnerColumnSettingsController::CATALOG as $table => $cols) {
            $this->assertNotContains(self::TICK, array_column($cols, 'id'), $table);
            $this->assertNotContains(self::TICK, OwnerColumnSettingsController::DEFAULT_VISIBLE[$table], $table);
        }

        // Conditional formatting: not a column, a compared column or a reference.
        $rule = ['op' => 'is_null', 'bg' => '#ffffff', 'compare_col' => self::TICK];
        $ref  = ['op' => '>', 'value' => ['type' => 'ref', 'table' => 'owner_private', 'col' => self::TICK]];
        $res = $this->postJson(route('owner.column-settings.col-format'), ['table' => 'owner_private', 'groups' => [
            ['cols' => [self::TICK], 'rules' => [$rule]], ['cols' => ['orders', self::TICK], 'rules' => [$rule, $ref]],
        ]])->assertOk();
        $this->assertStringNotContainsString(':ticked', $res->getContent());
        $this->assertSame(['orders'], array_keys($res->json('byCol')));
    }

    public function test_S_339_1_15_the_order_and_new_column_placement_are_the_same_with_and_without_a_tick(): void
    {
        $orders = function (): array {
            $out = [];
            foreach (array_keys(OwnerColumnSettingsController::CATALOG) as $t) $out[$t] = [$this->ctl()->loadConfig($t, 'CEO'), $this->ctl()->loadConfig($t, 'Marketing Staff 1')];

            return $out;
        };
        $row = ['order' => ['hold', 'action', 'adspent', 'orders'], 'hidden' => ['ship'], 'visible_by_role' => ['Marketing Staff 1' => ['action']]];
        $this->store($row);
        $without = $orders();
        $row['visible_by_role']['Marketing Staff 1'][] = self::TICK;
        $this->store($row);

        $this->assertSame($without, $orders());
        $this->assertSame(['hold', 'action', 'claude_action', ...self::OTHERS, 'adspent'], array_slice($without['owner_private'][0]['order'], 0, 7));
    }

    public function test_S_339_1_16_a_failed_read_of_the_setting_is_hidden_for_the_team(): void
    {
        $this->tick(...self::TEAM);
        $this->assertSame(self::TEAM, $this->ticked());

        Schema::rename('app_settings', 'app_settings_gone');
        $this->assertSame([], $this->ticked());
        $this->assertTrue($this->ctl()->roleSeesClaudeAction('CEO'));
        Schema::rename('app_settings_gone', 'app_settings');
        $this->assertSame(self::TEAM, $this->ticked());

        DB::table('app_settings')->where('key', self::KEY)->delete();
        $this->assertSame([], $this->ticked(), 'missing row');
    }

    /** The page's own script: tries to tick the four note columns for Marketing, and saves. */
    private function pageScript(string $section): array
    {
        [$out, $sent] = $this->runSettingsScript($this->settingsPage($section)[3], 'const ids=["claude_action","claude_reason","ceo_action","ceo_reason"],'
            . 'shown=()=>ids.filter(id=>s.isVisibleForRole(id,"Marketing Staff 1"));out={before:shown()};for(const id of ids)s.toggleRoleVisible(id,"Marketing Staff 1",true);out.after=shown();');

        return $out + ['sent' => $sent];
    }

    public function test_S_339_1_17_the_page_script_sends_a_plain_tick_and_the_real_save_stores_it(): void
    {
        $this->store(['visible_by_role' => ['Marketing Staff 1' => ['action', 'claude_action'], self::OIC => ['action', 'claude_action']]]);   // an old list

        $page = $this->pageScript('owner-private');
        $this->assertSame([], $page['before'], 'an old list starts unticked');
        $this->assertSame(['claude_action'], $page['after'], 'the other three stay locked');
        $this->assertStringNotContainsString(':ticked', json_encode($page['sent']));
        $this->postSettingsForm($page['sent']);
        $this->assertSame(['Marketing Staff 1'], $this->ticked());
        $this->assertSame(['claude_action'], $this->pageScript('owner-private')['before'], 'ticked after a reload');

        $breakdown = $this->pageScript('breakdown');
        $this->assertSame([[], []], [$breakdown['before'], $breakdown['after']]);
        $this->assertStringNotContainsString('claude_action', json_encode(array_filter($breakdown['sent'], fn ($f) => str_starts_with($f[0], 'visible_by_role'))));
    }

    // ── Amendment 2: a list that is sent empty, old tabs, and overlapping saves ──

    /** @return array<string, array{0: array<string, list<string>>}> */
    public static function mixes(): array
    {
        return [
            'one tick only'           => [['Marketing - OIC' => [], 'Marketing Staff 1' => ['claude_action:ticked']]],
            'ticks and other columns' => [['Marketing - OIC' => ['orders', 'claude_action:ticked'], 'Marketing Staff 1' => ['action', 'cpp', 'claude_action:ticked']]],
            'no ticks'                => [['Marketing - OIC' => ['orders'], 'Marketing Staff 1' => ['action', 'cpp']]],
            'nothing'                 => [['Marketing - OIC' => [], 'Marketing Staff 1' => []]],
        ];
    }

    #[DataProvider('mixes')]
    public function test_S_339_1_18_saving_the_page_without_a_change_keeps_ticks_and_other_columns(array $lists): void
    {
        $this->store(['order' => array_column(OwnerColumnSettingsController::CATALOG['owner_private'], 'id'), 'hidden' => ['ship'], 'visible_by_role' => $lists]);
        $before = $this->stored();

        [, $sent] = $this->runSettingsScript($this->settingsPage('owner-private')[3]);
        foreach (self::TEAM as $r) $this->assertContains(["visible_by_role[{$r}][]", ''], $sent, "{$r}: the page says that its list was sent");
        $this->postSettingsForm($sent);

        $this->assertSame($before, $this->stored());
    }

    /** @return array<string, array{0: mixed, 1: bool}> visible_by_role with nothing in it, sent as JSON or as a form */
    public static function emptyLists(): array
    {
        return [
            'JSON, empty lists'       => [['Marketing Staff 1' => [], 'Marketing - OIC' => []], true],
            'JSON, empty values'      => [['Marketing Staff 1' => [''], 'Marketing - OIC' => ['', null]], true],
            'JSON, one role, empty'   => [['Marketing Staff 1' => []], true],
            'form, empty values'      => [['Marketing Staff 1' => [''], 'Marketing - OIC' => ['']], false],
            'form, one empty value'   => [['Marketing Staff 1' => ['']], false],
        ];
    }

    #[DataProvider('emptyLists')]
    public function test_S_339_1_19_lists_posted_empty_untick_both_roles(array $lists, bool $json): void
    {
        $this->tick(...self::TEAM);
        $fields = ['table' => 'owner_private', 'visible_by_role' => $lists];
        $res = $json ? $this->postJson(route('owner.column-settings.save'), $fields) : $this->post(route('owner.column-settings.save'), $fields);

        $res->assertOk()->assertJson(['ok' => true]);
        $this->assertSame([self::OIC => [], 'Marketing Staff 1' => []], $this->stored()['visible_by_role']);
        $this->assertSame([], $this->ticked());
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> section, table, saved settings key */
    public static function otherSections(): array
    {
        return ['breakdown' => ['breakdown', 'breakdown', 'breakdown_cols'], 'campaigns' => ['campaigns', 'campaigns', 'campaigns_cols'],
            'daily summary' => ['daily-summary', 'daily_summary', 'daily_summary_cols']];
    }

    #[DataProvider('otherSections')]
    public function test_S_339_1_20_the_other_settings_pages_send_and_save_as_before(string $section, string $table, string $key): void
    {
        $ids = array_column(OwnerColumnSettingsController::CATALOG[$table], 'id');
        $lists = $table === 'daily_summary' ? [] : [self::OIC => [$ids[1], $ids[0]], 'Marketing Staff 1' => [$ids[2]]];
        $this->store(['order' => $ids, 'hidden' => [$ids[0]], 'visible_by_role' => $lists], $key);
        $roleFields = fn (array $sent) => array_values(array_filter($sent, fn ($f) => str_starts_with($f[0], 'visible_by_role')));

        // Unchanged: exactly one field for each visible column, and the same saved lists.
        [, $sent] = $this->runSettingsScript($this->settingsPage($section)[3]);
        $want = [];
        foreach ($lists as $r => $list) foreach ($list as $id) $want[] = ["visible_by_role[{$r}][]", $id];
        $this->assertSame($want, $roleFields($sent));
        $this->postSettingsForm($sent);
        $saved = $this->stored($key);
        foreach ($lists as $r => $list) $this->assertSame($list, $saved['visible_by_role'][$r]);

        // No box at all: no role field is sent, and the saved lists stay, as before this spec.
        [, $sent] = $this->runSettingsScript($this->settingsPage($section)[3], 's.resetDefaults();');
        $this->assertSame([], $roleFields($sent));
        $this->postSettingsForm($sent);
        $this->assertSame($saved['visible_by_role'], $this->stored($key)['visible_by_role']);
    }

    public function test_S_339_1_21_an_old_tabs_form_without_lists_drops_only_the_ticks(): void
    {
        $lists = [self::OIC => ['orders', self::TICK], 'Marketing Staff 1' => ['action', 'cpp', self::TICK]];
        $row = ['order' => ['action', 'orders', 'cpp'], 'hidden' => ['ship'], 'visible_by_role' => $lists];
        $plain = [self::OIC => ['orders'], 'Marketing Staff 1' => ['action', 'cpp']];

        // The settings page of before amendment 2, with no box ticked: a form without any visible_by_role.
        $this->store($row);
        $this->post(route('owner.column-settings.save'), ['table' => 'owner_private', 'order' => ['orders', 'action'], 'hidden' => ['ship']])->assertOk();
        $this->assertSame([], $this->ticked());
        $this->assertSame($plain, $this->stored()['visible_by_role'], 'the other columns stay as before this spec');

        // Every order-only save (a dragged column) is JSON: it keeps the ticks.
        foreach ([['order' => ['cpp', 'action']], ['hidden' => ['cpp']], ['order' => ['cpp'], 'hidden' => []]] as $fields) {
            $this->store($row);
            $this->saveCols($fields)->assertOk();
            $this->assertSame($lists, $this->stored()['visible_by_role']);
        }
        foreach (['owner/private', 'item/index', 'item/_suppliers_js', 'owner/private-daily'] as $view) {
            $src = file_get_contents(resource_path("views/{$view}.blade.php"));
            $at = strpos($src, "fetch('{{ route('owner.column-settings.save') }}', {");
            $this->assertNotFalse($at, $view);
            $this->assertMatchesRegularExpression("/'Content-Type': 'application\/json'.*?body: JSON\.stringify\(\{ table: '[a-z_]+', order/s", substr($src, $at, 400), "{$view}: sends JSON");
        }

        // Another table's form without lists keeps them.
        $this->store(['visible_by_role' => $plain], 'campaigns_cols');
        $kept = $this->ctl()->loadConfigMatrix('campaigns')['visible_by_role'];
        $this->post(route('owner.column-settings.save'), ['table' => 'campaigns', 'order' => ['name']])->assertOk();
        $this->assertSame($kept, $this->stored('campaigns_cols')['visible_by_role']);
    }

    /** @return array<string, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], array_combine($k = array_keys(OwnerColumnSettingsController::CATALOG), $k));
    }

    /**
     * SQLite ignores row locks, so this checks the order: the lock of the live row is the first thing in the
     * transaction, and everything else comes after it. Before the transaction there is only the look whether the row
     * exists. Without a live row, all of it is as before: no transaction and no lock (a lock would take the gap of a
     * missing row, which other settings share). The lock itself is proven on MySQL by tests/perf/lock339.php.
     */
    #[DataProvider('tables')]
    public function test_S_339_1_22_save_default_and_reset_lock_the_live_row_before_they_read(string $table): void
    {
        $cols = "{$table}_cols";
        $db = DB::connection();
        $log = [];
        $db->setQueryGrammar(new class($db, $log) extends SQLiteGrammar {
            public function __construct($db, private array &$log)
            {
                parent::__construct($db);
            }

            protected function compileLock(Builder $query, $value)
            {
                if ($value === true) $this->log[] = ['lock', $query->wheres[0]['value'], DB::transactionLevel()];

                return '';
            }
        });
        $db->beforeExecuting(function ($sql, $bindings) use (&$log, $cols) {
            foreach ([$cols, "{$cols}_default"] as $key) {
                if (str_contains($sql, 'app_settings') && in_array($key, $bindings, true)) $log[] = [strtok($sql, ' '), $key, DB::transactionLevel()];
            }
        });

        foreach ([true, false] as $live) {
            foreach (['save', 'save-as-default', 'reset-to-default'] as $name) {
                DB::table('app_settings')->whereIn('key', [$cols, "{$cols}_default"])->delete();
                if ($live) $this->store(['order' => []], $cols);
                if ($name === 'reset-to-default') $this->store(['order' => []], "{$cols}_default");
                $log = [];
                $name === 'save' ? $this->saveCols(['order' => []], $table)->assertOk() : $this->button($name, $table);
                $msg = "{$name}, " . ($live ? 'with' : 'without') . ' a live row';

                $this->assertSame(['select', $cols, 0], $log[0], "{$msg}: first the look whether the live row exists");
                $rest = array_slice($log, 1);
                $this->assertNotEmpty(array_filter($rest, fn ($l) => in_array($l[0], ['update', 'insert'], true)), "{$msg}: it writes");
                $this->assertSame([$live ? 1 : 0], array_values(array_unique(array_column($rest, 2))), "{$msg}: the transaction");
                $this->assertSame($live ? [['lock', $cols, 1]] : [], array_values(array_filter($rest, fn ($l) => $l[0] === 'lock')), "{$msg}: only the live row is locked");
                if ($live) $this->assertSame([['lock', $cols, 1], ['select', $cols, 1]], array_slice($rest, 0, 2), "{$msg}: the lock comes first");
            }
        }
    }
}
