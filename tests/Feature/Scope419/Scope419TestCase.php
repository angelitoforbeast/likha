<?php

namespace Tests\Feature\Scope419;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Models\User;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;

require_once __DIR__ . '/../Company/368b/B/SliceBTestCase.php';

/**
 * Spec 419: the screens that list chats, orders and customers per Facebook page follow the team while the company's
 * "Page access follows the org chart" switch is on, and are exactly as before while it is off.
 *
 * World (as spec 415's ClosedPagesTest): Shop L (page id 1001) is Likha's; Shop I (2001) and Shop I2 (2002) are
 * Incepxion's. Incepxion's chart puts Shop I in team A, with a Marketing person (staff) placed in it. Also of Incepxion: a
 * "Marketing - OIC" person not placed on the chart (oic) and the CEO (ceo). The identity switch is on (spec 389).
 */
abstract class Scope419TestCase extends SliceBTestCase
{
    protected const I2 = 'Shop I2';

    protected User $staff;
    protected User $oic;
    protected User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf(self::I2, 'incepxion');
        foreach ([self::L => '1001', self::I => '2001', self::I2 => '2002'] as $page => $pid) {
            $this->pageId($page, $pid);
            foreach (['token', 'flow.shipping', 'field.message'] as $k) PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => $k, 'value' => 'x', 'active' => true]);
        }
        BotcakeChat::forgetPageMap();
        $this->staff = $this->userOf('incepxion', 'Marketing Staff 1');
        $this->oic = $this->userOf('incepxion', 'Marketing - OIC');
        $this->ceo = $this->userOf('incepxion', 'CEO');
        $this->teamA();
        // Both marketing roles open Chatblast (the inbox and the chats) and the Page Settings (customers).
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $link = DB::table('nav_links')->where('route_url', $url)->value('id')
                ?? DB::table('nav_links')->insertGetId(['key' => 'k419' . md5($url), 'label' => 'L419', 'route_url' => $url, 'sort_order' => 99, 'is_active' => true]);
            foreach (['Marketing Staff 1', 'Marketing - OIC'] as $role) {
                DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => $role], ['is_visible' => true]);
            }
        }
        Company::flush();
    }

    /** Incepxion's chart: team A holds Shop I, the staff (Marketing) in it. */
    private function teamA(): void
    {
        $box = fn (int $n) => sprintf('b%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => (int) $this->ceo->id],
            ['id' => $box(3), 'title' => 'Team A', 'parent_id' => $box(1), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => (int) $this->staff->id],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing Staff 1' => 'staff', 'Marketing - OIC' => 'team-leader'],
            'boxes' => [$box(3) => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => [self::I]]]], 'held' => []]];
        foreach (['company.incepxion.org_chart' => json_encode($chart), 'company.incepxion.org_chart_version' => '1', 'site_identity.enabled' => '1'] as $k => $v) {
            DB::table('app_settings')->updateOrInsert(['key' => $k], ['value' => $v]);
        }
    }

    /** The company's "Page access follows the org chart" switch. */
    protected function switchOn(): void
    {
        TeamPages::setByChart('incepxion', true);
    }

    protected function signedAs(User $user): static
    {
        return $this->actingAs($user->fresh());
    }

    /** MySQL functions some screens use, for sqlite. */
    protected function mysqlFunctions(): void
    {
        $pdo = DB::connection()->getPdo();
        $add = fn (string $name, callable $fn, int $args) => method_exists($pdo, 'createFunction')
            ? $pdo->createFunction($name, $fn, $args) : $pdo->sqliteCreateFunction($name, $fn, $args);
        $add('CHAR_LENGTH', fn ($s) => mb_strlen((string) $s), 1);
        $add('STR_TO_DATE', function ($value, $format) {
            $php = strtr((string) $format, ['%H' => 'H', '%i' => 'i', '%d' => 'd', '%m' => 'm', '%Y' => 'Y']);
            $d = \DateTime::createFromFormat('!' . $php, trim((string) $value));

            return $d ? $d->format(str_contains($php, 'H') ? 'Y-m-d H:i:s' : 'Y-m-d') : null;
        }, 2);
    }
}
