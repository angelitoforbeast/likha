<?php

namespace Tests\Feature\Org389;

use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 389 tests: the spec 379 identity API base (two active companies, Incepxion the server's, Likha the second; the
 * identity switch on) plus page settings, so each company has Facebook pages of its own (made-up names and ids).
 */
abstract class Org389TestCase extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_17_100000_create_page_settings_table.php']]);
    }

    /** A Facebook page of $co: its botcake page id row and its company row. */
    protected function fbPage(string $name, string $pageId, string $co = 'likha'): void
    {
        DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pageId,
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->tagPage($name, $co);
    }

    protected function stored(string $co = 'likha'): array
    {
        return json_decode((string) DB::table('app_settings')->where('key', "company.{$co}.org_chart")->value('value'), true) ?? ['v' => 1, 'boxes' => [], 'adds' => []];
    }

    protected function ver(string $co = 'likha'): int
    {
        return (int) DB::table('app_settings')->where('key', "company.{$co}.org_chart_version")->value('value');
    }

    /** A chart write through the API with the current version. */
    protected function w(User $actor, string $method, string $path, array $body): TestResponse
    {
        return $this->api($method, $path, $body + ['version' => $this->ver(\App\Support\Company::ofUser($actor))], $actor);
    }

    /** Adds a box through the API; its id. */
    protected function box(User $actor, string $title, ?string $parent = null): string
    {
        $key = bin2hex(random_bytes(16));
        $this->w($actor, 'POST', 'chart/boxes', ['title' => $title, 'parent_id' => $parent, 'add_key' => $key])->assertOk();
        $boxes = $this->stored(Company::ofUser($actor))['boxes'];

        return end($boxes)['id'];
    }

    protected function fill(User $actor, string $box, User $person): void
    {
        $this->w($actor, 'PATCH', "chart/boxes/{$box}", ['user_id' => $person->id])->assertOk();
    }

    protected function level(User $actor, string $box, ?string $level): TestResponse
    {
        return $this->w($actor, 'PATCH', "chart/boxes/{$box}", ['level' => $level]);
    }

    protected function team(User $actor, string $box, ?array $team, bool $confirm = false): TestResponse
    {
        return $this->w($actor, 'PATCH', "chart/boxes/{$box}", ['team' => $team] + ($confirm ? ['confirm_move' => true] : []));
    }

    /** What the helper says $user sees: null for every page, else the names. */
    protected function sees(User $user): ?array
    {
        return \App\Support\OrgChart\TeamPages::visibleTo((int) $user->id);
    }

    /** An error answer's code and message. */
    protected function refusal(TestResponse $r, int $status, string $code): array
    {
        $r->assertStatus($status);
        $this->assertSame($code, $r->json('error'), $r->getContent());

        return $r->json();
    }
}
